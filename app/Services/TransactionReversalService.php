<?php

namespace App\Services;

use App\Enums\DocumentType;
use App\Enums\MovementType;
use App\Models\Branch;
use App\Models\CashDrawer;
use App\Models\InventoryMovement;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Refund;
use App\Models\RefundItem;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\TransactionVoid;
use App\Models\User;
use App\Support\Money;
use App\Support\MovingAverage;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Takes a sale back. A void cancels the whole transaction. A refund gives back part of it, either for
 * goods that came back or for money paid beyond what is owed. Nothing is deleted. Payments are marked
 * reversed or refunded against, stock comes back through new ledger lines, and cash leaves the drawer
 * through new cash movements. Both need an approver who types their own password.
 */
class TransactionReversalService
{
    public function __construct(
        private readonly InventoryService $inventory,
        private readonly Reauthenticator $reauth,
        private readonly DocumentNumberService $numbers,
        private readonly CashDrawerService $drawers,
        private readonly AuditLogger $audit,
        private readonly RepairBilling $billing,
    ) {}

    /**
     * @param  array{username?: string|null, password?: string|null}  $approval
     */
    public function void(User $actor, Transaction $transaction, string $reason, string $disposition, array $approval): Transaction
    {
        $this->authorizeActor($actor, $transaction);
        $approver = $this->reauth->approver($actor, $approval['username'] ?? null, $approval['password'] ?? null, 'transactions.void', $transaction->branch_id);

        return DB::transaction(function () use ($actor, $transaction, $reason, $disposition, $approver): Transaction {
            $locked = $this->lock($transaction);

            if ($locked->status === Transaction::VOIDED) {
                throw ValidationException::withMessages(['reason' => __('This transaction is already voided.')]);
            }
            if ($locked->type === 'repair') {
                throw ValidationException::withMessages(['reason' => __('The work on a repair cannot be undone. Refund the money instead.')]);
            }
            if (Money::of((string) $locked->refunded_total)->isPositive() || Money::of((string) $locked->returned_total)->isPositive()) {
                throw ValidationException::withMessages(['reason' => __('Part of this transaction was already refunded. Refund the rest instead of voiding it.')]);
            }

            $branch = Branch::query()->withoutGlobalScopes()->findOrFail($locked->branch_id);

            $void = new TransactionVoid;
            $void->forceFill([
                'organization_id' => $locked->organization_id,
                'branch_id' => $locked->branch_id,
                'transaction_id' => $locked->id,
                'reason' => $reason,
                'stock_disposition' => $disposition,
                'authorized_by' => $approver->id,
                'voided_by' => $actor->id,
                'voided_at' => now(),
            ])->save();

            // Goods first, in product order, so two voids cannot wait on each other.
            foreach ($locked->items()->get() as $item) {
                $this->returnStock($actor, $branch, $locked, $item, (int) $item->quantity, $disposition);
            }

            $drawer = null;
            $refunded = Money::zero();
            foreach ($locked->payments()->where('status', Payment::POSTED)->orderBy('id')->get() as $payment) {
                $refund = $this->refundPayment($actor, $approver, $locked, $payment, Money::of((string) $payment->amount), $reason, $void->id, $drawer);
                $refunded = $refunded->add((string) $refund->amount);
                $payment->forceFill(['status' => Payment::REVERSED])->save();
            }

            $locked->forceFill(['status' => Transaction::VOIDED, 'refunded_total' => (string) $refunded, 'balance' => '0.00'])->save();
            $this->billing->refreshFromTransaction($locked);

            $this->audit->record('transaction.voided', $locked, ['status' => Transaction::COMPLETED], [
                'status' => Transaction::VOIDED, 'refunded' => (string) $refunded, 'stock' => $disposition, 'authorized_by' => $approver->id,
            ], $reason, branchId: $locked->branch_id, actor: $actor);

            return $locked;
        });
    }

    /**
     * @param  array<int|string, array{quantity?: int|string|null, disposition?: string|null}>  $lines  transaction item id => quantity returned
     * @param  array{username?: string|null, password?: string|null}  $approval
     * @return list<Refund>
     */
    public function refund(User $actor, Transaction $transaction, array $lines, ?string $overpayment, string $reason, array $approval): array
    {
        $this->authorizeActor($actor, $transaction);
        $approver = $this->reauth->approver($actor, $approval['username'] ?? null, $approval['password'] ?? null, 'refunds.process', $transaction->branch_id);

        return DB::transaction(function () use ($actor, $transaction, $lines, $overpayment, $reason, $approver): array {
            $locked = $this->lock($transaction);

            if ($locked->status === Transaction::VOIDED) {
                throw ValidationException::withMessages(['reason' => __('This transaction was voided.')]);
            }
            $returning = array_filter($lines, fn ($l) => (int) ($l['quantity'] ?? 0) > 0);
            if ($returning !== [] && $locked->status !== Transaction::COMPLETED) {
                throw ValidationException::withMessages(['reason' => __('Goods can only be returned from a completed sale.')]);
            }
            if ($returning !== [] && $locked->type === 'repair') {
                throw ValidationException::withMessages(['reason' => __('The work on a repair cannot be returned. Refund the money instead.')]);
            }
            if ($returning === [] && blank($overpayment)) {
                throw ValidationException::withMessages(['items' => __('Choose what is coming back, or enter the money to hand back.')]);
            }

            $branch = Branch::query()->withoutGlobalScopes()->findOrFail($locked->branch_id);
            $items = $locked->items()->orderBy('id')->get()->keyBy('id');

            // What each line is worth per unit returned, and what is left to return.
            $value = Money::zero();
            $plan = [];
            foreach ($returning as $itemId => $line) {
                $item = $items->get((int) $itemId) ?? throw ValidationException::withMessages(['items' => __('A line does not belong to this transaction.')]);
                $quantity = (int) ($line['quantity'] ?? 0);
                $done = $this->returnedQuantity($item);
                $left = (int) $item->quantity - $done;
                if ($quantity > $left) {
                    throw ValidationException::withMessages(["items.{$itemId}" => __('Only :n of :name can still be returned.', ['n' => $left, 'name' => $item->description])]);
                }
                $amount = $quantity === $left
                    ? Money::of((string) $item->line_total)->sub($this->returnedAmount($item))
                    : Money::of(bcdiv(bcmul(Money::of((string) $item->line_total)->numeric(), MovingAverage::num($quantity), 8), MovingAverage::num((int) $item->quantity), 8));
                $value = $value->add($amount);
                $plan[] = ['item' => $item, 'quantity' => $quantity, 'amount' => $amount, 'disposition' => ($line['disposition'] ?? 'restock') === 'damage' ? 'damage' : 'restock'];
            }

            $newReturned = Money::of((string) $locked->returned_total)->add($value);
            $kept = Money::of((string) $locked->amount_paid)->sub((string) $locked->refunded_total);
            $owedAfter = Money::of((string) $locked->grand_total)->sub($newReturned);
            $owedAfter = $owedAfter->isPositive() ? $owedAfter : Money::zero();
            $extra = $kept->sub($owedAfter);

            if ($returning !== []) {
                // Money goes back only for what was actually paid. A sale left on account has nothing to give back.
                $back = $value->min($extra->isPositive() ? $extra : Money::zero());
                if (! $back->isPositive()) {
                    throw ValidationException::withMessages(['items' => __('Nothing was paid beyond what is still owed, so there is no money to hand back. Void the sale instead.')]);
                }
            } else {
                $back = Money::of((string) $overpayment);
                $room = $locked->overpaid();
                if (! $back->isPositive() || $back->compare($room) > 0) {
                    throw ValidationException::withMessages(['overpayment' => __('Only :amount was paid beyond what is owed.', ['amount' => (string) $room])]);
                }
            }

            foreach ($plan as $p) {
                $this->returnStock($actor, $branch, $locked, $p['item'], $p['quantity'], $p['disposition'], (int) $p['item']->quantity);
            }

            // Hand the money back to the payments it came from, newest first.
            $drawer = null;
            $refunds = [];
            $left = $back;
            foreach ($locked->payments()->where('status', Payment::POSTED)->orderByDesc('id')->get() as $payment) {
                if (! $left->isPositive()) {
                    break;
                }
                $room = Money::of((string) $payment->amount)->sub($this->refundedOn($payment));
                $give = $left->min($room);
                if (! $give->isPositive()) {
                    continue;
                }
                $refunds[] = $this->refundPayment($actor, $approver, $locked, $payment, $give, $reason, null, $drawer);
                $left = $left->sub($give);
            }

            if ($plan !== [] && $refunds !== []) {
                foreach ($plan as $p) {
                    (new RefundItem)->forceFill([
                        'refund_id' => $refunds[0]->id,
                        'transaction_item_id' => $p['item']->id,
                        'quantity' => $p['quantity'],
                        'amount' => (string) $p['amount'],
                        'stock_disposition' => $p['disposition'],
                    ])->save();
                }
            }

            $locked->forceFill([
                'refunded_total' => (string) Money::of((string) $locked->refunded_total)->add($back),
                'returned_total' => (string) $newReturned,
            ]);
            $locked->forceFill(['balance' => (string) $locked->owing()])->save();
            $this->billing->refreshFromTransaction($locked);

            $this->audit->record('transaction.refunded', $locked, [], [
                'amount' => (string) $back, 'returned_value' => (string) $value, 'lines' => count($plan), 'authorized_by' => $approver->id,
            ], $reason, branchId: $locked->branch_id, actor: $actor);

            return $refunds;
        });
    }

    private function authorizeActor(User $actor, Transaction $transaction): void
    {
        abort_unless($actor->can('transactions.view') && $actor->canAccessBranch($transaction->branch_id), 403);
    }

    private function lock(Transaction $transaction): Transaction
    {
        /** @var Transaction */
        return Transaction::withoutGlobalScopes()->whereKey($transaction->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Puts goods from one line back, or writes them off as damaged. `$ofQuantity` is how many units the
     * line was sold as, so a part-return of a package takes back only its share of each component.
     */
    private function returnStock(User $actor, Branch $branch, Transaction $transaction, TransactionItem $item, int $quantity, string $disposition, ?int $ofQuantity = null): void
    {
        $ofQuantity ??= (int) $item->quantity;
        $sold = InventoryMovement::withoutGlobalScopes()
            ->where('reference_type', $item->getMorphClass())->where('reference_id', $item->id)->where('movement_type', MovementType::Sale->value)
            ->orderBy('product_id')->orderBy('id')->get();

        foreach ($sold as $movement) {
            $units = intdiv(abs($movement->quantity) * $quantity, $ofQuantity);
            if ($units === 0) {
                continue;
            }
            $product = Product::query()->withTrashed()->withoutGlobalScopes()->findOrFail($movement->product_id);
            $note = "{$transaction->transaction_number} returned";

            $this->inventory->move($actor, $branch, $product, MovementType::ReturnIn, $units, $item, MovingAverage::num((string) $movement->unit_cost), $note);
            if ($disposition === 'damage') {
                $this->inventory->move($actor, $branch, $product, MovementType::Damaged, -$units, $item, notes: "{$note}, damaged");
            }
        }
    }

    /**
     * Gives money back against one payment, from the drawer when it was cash.
     *
     * @param  CashDrawer|null  $drawer  locked once, the first time cash is needed
     */
    private function refundPayment(User $actor, User $approver, Transaction $transaction, Payment $payment, Money $amount, string $reason, ?int $voidId, ?CashDrawer &$drawer): Refund
    {
        $method = $payment->method()->firstOrFail();
        $branch = Branch::query()->withoutGlobalScopes()->findOrFail($transaction->branch_id);

        if ($method->isCash() && $drawer === null) {
            $open = $this->drawers->openFor($actor, $transaction->branch_id)
                ?? throw ValidationException::withMessages(['drawer' => __('Open your cash drawer first. The cash is handed back from it.')]);
            $drawer = $this->drawers->lockOpen($open);
        }
        if ($method->isCash() && $drawer !== null && $amount->compare($this->drawers->expected($drawer)) > 0) {
            throw ValidationException::withMessages(['drawer' => __('There is only :cash in your drawer. Put cash in first, or refund another way.', ['cash' => (string) $this->drawers->expected($drawer)])]);
        }

        $refund = new Refund;
        $refund->forceFill([
            'organization_id' => $transaction->organization_id,
            'branch_id' => $transaction->branch_id,
            'refund_number' => $this->numbers->next(DocumentType::Refund, $branch),
            'transaction_id' => $transaction->id,
            'payment_id' => $payment->id,
            'payment_method_id' => $method->id,
            'transaction_void_id' => $voidId,
            'amount' => (string) $amount,
            'reason' => $reason,
            'authorized_by' => $approver->id,
            'requested_by' => $actor->id,
            'refunded_at' => now(),
            'cash_drawer_id' => $method->isCash() ? $drawer?->id : null,
        ])->save();

        if ($method->isCash() && $drawer !== null) {
            $this->drawers->write($drawer, 'refund', 'out', $amount, $actor, $reason, ['refund_id' => $refund->id]);
        }

        return $refund;
    }

    private function refundedOn(Payment $payment): Money
    {
        return Money::of((string) DB::table('refunds')->where('payment_id', $payment->id)->sum('amount'));
    }

    private function returnedQuantity(TransactionItem $item): int
    {
        return (int) DB::table('refund_items')->where('transaction_item_id', $item->id)->sum('quantity');
    }

    private function returnedAmount(TransactionItem $item): Money
    {
        return Money::of((string) DB::table('refund_items')->where('transaction_item_id', $item->id)->sum('amount'));
    }

    /**
     * What can still be returned on each line of a transaction, for the screens.
     *
     * @return Collection<int, int> item id => units left
     */
    public function returnable(Transaction $transaction): Collection
    {
        return $transaction->items()->get()->mapWithKeys(fn (TransactionItem $i) => [$i->id => (int) $i->quantity - $this->returnedQuantity($i)]);
    }
}
