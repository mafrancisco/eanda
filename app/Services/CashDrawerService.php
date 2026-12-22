<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\CashDrawer;
use App\Models\CashMovement;
use App\Models\User;
use App\Support\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cash drawers and the cash ledger. A cashier opens a drawer, every cash event writes an immutable
 * movement, and closing compares what the ledger expects with what was counted.
 */
class CashDrawerService
{
    public function __construct(private readonly AuditLogger $audit, private readonly SettingsService $settings) {}

    /** The user's open drawer in a branch, if any. */
    public function openFor(User $user, int $branchId): ?CashDrawer
    {
        return CashDrawer::withoutGlobalScopes()->where('cashier_id', $user->id)->where('branch_id', $branchId)->where('status', CashDrawer::OPEN)->first();
    }

    public function open(User $actor, Branch $branch, string $openingBalance): CashDrawer
    {
        abort_unless($actor->can('cash-drawer.open-close') && $actor->canAccessBranch($branch), 403);

        $opening = Money::of($openingBalance);
        if ($opening->isNegative()) {
            throw ValidationException::withMessages(['opening_balance' => __('The opening balance cannot be negative.')]);
        }

        try {
            return DB::transaction(function () use ($actor, $branch, $opening): CashDrawer {
                // Two requests from the same cashier queue here. Without this they race into the unique index and deadlock.
                User::withoutGlobalScopes()->whereKey($actor->id)->lockForUpdate()->value('id');
                if ($this->openFor($actor, $branch->id) !== null) {
                    throw ValidationException::withMessages(['opening_balance' => __('You already have an open drawer in this branch.')]);
                }

                $drawer = new CashDrawer;
                $drawer->forceFill([
                    'organization_id' => $branch->organization_id,
                    'branch_id' => $branch->id,
                    'cashier_id' => $actor->id,
                    'business_date' => now($branch->organization->timezone)->toDateString(),
                    'opened_at' => now(),
                    'opening_balance' => (string) $opening,
                    'status' => CashDrawer::OPEN,
                ])->save();

                if ($opening->isPositive()) {
                    $this->write($drawer, 'opening', 'in', $opening, $actor, null);
                }
                $this->audit->record('cash_drawer.opened', $drawer, [], ['opening_balance' => (string) $opening], branchId: $branch->id, actor: $actor);

                return $drawer;
            });
        } catch (UniqueConstraintViolationException) {
            // The database allows one open drawer per cashier and branch, even for two requests at once.
            throw ValidationException::withMessages(['opening_balance' => __('You already have an open drawer in this branch.')]);
        }
    }

    /** Cash put into or taken out of the drawer by hand, for example change money or a bank drop. */
    public function manualMovement(User $actor, CashDrawer $drawer, string $direction, string $amount, string $reason): CashMovement
    {
        abort_unless($actor->can('cash-movements.record') && $actor->id === $drawer->cashier_id && $actor->canAccessBranch($drawer->branch_id), 403);

        $money = Money::of($amount);
        if (! $money->isPositive()) {
            throw ValidationException::withMessages(['amount' => __('Enter an amount above zero.')]);
        }

        return DB::transaction(function () use ($actor, $drawer, $direction, $money, $reason): CashMovement {
            $locked = $this->lockOpen($drawer);

            if ($direction === 'out' && $money->compare($this->expected($locked)) > 0) {
                throw ValidationException::withMessages(['amount' => __('There is only :cash in the drawer.', ['cash' => $this->expected($locked)])]);
            }

            $movement = $this->write($locked, $direction === 'in' ? 'cash_in' : 'cash_out', $direction, $money, $actor, $reason);
            $this->audit->record('cash_drawer.'.($direction === 'in' ? 'cash_in' : 'cash_out'), $locked, [], ['amount' => (string) $money, 'reason' => $reason], $reason, branchId: $locked->branch_id, actor: $actor);

            return $movement;
        });
    }

    /**
     * Writes one ledger line. Call inside the transaction that caused it, with the drawer locked by lockOpen().
     *
     * @param  array{payment_id?: int, expense_id?: int, refund_id?: int}  $links
     */
    public function write(CashDrawer $drawer, string $type, string $direction, Money $amount, User $by, ?string $reason, array $links = []): CashMovement
    {
        $movement = new CashMovement;
        $movement->forceFill([
            'organization_id' => $drawer->organization_id,
            'branch_id' => $drawer->branch_id,
            'cash_drawer_id' => $drawer->id,
            'type' => $type,
            'direction' => $direction,
            'amount' => (string) $amount,
            'payment_id' => $links['payment_id'] ?? null,
            'expense_id' => $links['expense_id'] ?? null,
            'refund_id' => $links['refund_id'] ?? null,
            'reason' => $reason,
            'created_by' => $by->id,
        ])->save();

        return $movement;
    }

    /** Locks the drawer row and checks it is still open, so nothing is written after it closes. */
    public function lockOpen(CashDrawer $drawer): CashDrawer
    {
        /** @var CashDrawer $locked */
        $locked = CashDrawer::withoutGlobalScopes()->whereKey($drawer->id)->lockForUpdate()->firstOrFail();

        if ($locked->status !== CashDrawer::OPEN) {
            throw ValidationException::withMessages(['drawer' => __('This drawer has been closed. Open a new one.')]);
        }

        return $locked;
    }

    /** What the ledger says should be in the till: cash in minus cash out. */
    public function expected(CashDrawer $drawer): Money
    {
        $row = DB::table('cash_movements')->where('cash_drawer_id', $drawer->id)
            ->selectRaw("COALESCE(SUM(CASE WHEN direction = 'in' THEN amount ELSE -amount END), 0) AS net")->first();

        return Money::of((string) $row->net);
    }

    public function close(User $actor, CashDrawer $drawer, string $counted, ?string $note): CashDrawer
    {
        abort_unless($actor->can('cash-drawer.open-close') && $actor->canAccessBranch($drawer->branch_id)
            && ($actor->id === $drawer->cashier_id || $actor->can('cash-drawer.reconcile')), 403);

        $count = Money::of($counted);
        if ($count->isNegative()) {
            throw ValidationException::withMessages(['counted_cash' => __('The counted cash cannot be negative.')]);
        }

        return DB::transaction(function () use ($actor, $drawer, $count, $note): CashDrawer {
            $locked = $this->lockOpen($drawer);
            $expected = $this->expected($locked);
            $variance = $count->sub($expected);
            $tolerance = Money::of((string) $this->settings->get($locked->organization_id, 'sales.drawer_variance_tolerance', '0.00'));

            $off = $variance->isNegative() ? Money::zero()->sub($variance) : $variance;
            if ($off->compare($tolerance) > 0 && blank($note)) {
                throw ValidationException::withMessages(['close_note' => __('The count is off by :amount. Say why before closing.', ['amount' => (string) $off])]);
            }

            $locked->forceFill([
                'status' => CashDrawer::CLOSED,
                'closed_at' => now(),
                'expected_cash' => (string) $expected,
                'counted_cash' => (string) $count,
                'variance' => (string) $variance,
                'close_note' => $note,
            ])->save();

            $this->audit->record('cash_drawer.closed', $locked, ['status' => CashDrawer::OPEN], [
                'status' => CashDrawer::CLOSED, 'expected_cash' => (string) $expected, 'counted_cash' => (string) $count, 'variance' => (string) $variance,
            ], $note, branchId: $locked->branch_id, actor: $actor);

            return $locked;
        });
    }

    public function reconcile(User $actor, CashDrawer $drawer, ?string $note): CashDrawer
    {
        abort_unless($actor->can('cash-drawer.reconcile') && $actor->canAccessBranch($drawer->branch_id), 403);

        return DB::transaction(function () use ($actor, $drawer, $note): CashDrawer {
            /** @var CashDrawer $locked */
            $locked = CashDrawer::withoutGlobalScopes()->whereKey($drawer->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== CashDrawer::CLOSED) {
                throw ValidationException::withMessages(['drawer' => __('Only a closed drawer can be reconciled.')]);
            }
            // The person who counted the drawer should not be the one who signs it off, unless they are the owner.
            if ($locked->cashier_id === $actor->id && ! $actor->can('branches.access-all')) {
                throw ValidationException::withMessages(['drawer' => __('Another manager must reconcile a drawer you closed.')]);
            }
            if ($locked->variance !== null && ! Money::of((string) $locked->variance)->isZero() && blank($note)) {
                throw ValidationException::withMessages(['reconcile_note' => __('This drawer has a variance. Add a note before reconciling.')]);
            }

            $locked->forceFill(['status' => CashDrawer::RECONCILED, 'reconciled_by' => $actor->id, 'reconciled_at' => now(), 'reconcile_note' => $note])->save();
            $this->audit->record('cash_drawer.reconciled', $locked, ['status' => CashDrawer::CLOSED], ['status' => CashDrawer::RECONCILED], $note, branchId: $locked->branch_id, actor: $actor);

            return $locked;
        });
    }
}
