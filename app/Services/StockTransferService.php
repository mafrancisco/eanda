<?php

namespace App\Services;

use App\Enums\DocumentType;
use App\Enums\MovementType;
use App\Exceptions\InsufficientStockException;
use App\Models\Branch;
use App\Models\InventoryTransfer;
use App\Models\InventoryTransferItem;
use App\Models\Product;
use App\Models\User;
use App\Support\MovingAverage;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Moves stock between branches in steps: requested, approved, released (stock leaves the source),
 * received (stock enters the destination). Release and receive each write ledger lines. A short
 * receipt is flagged and a manager has to resolve it. Anything that moves stock runs in one
 * transaction, so a failure leaves nothing half done.
 */
class StockTransferService
{
    public function __construct(
        private readonly InventoryService $inventory,
        private readonly DocumentNumberService $numbers,
        private readonly AuditLogger $audit,
        private readonly StockNotifier $notifier,
    ) {}

    /** @param  list<array{product_id: int, quantity: int}>  $items */
    public function request(User $actor, Branch $from, Branch $to, array $items, ?string $notes): InventoryTransfer
    {
        abort_unless($actor->can('transfers.request'), 403);
        abort_unless($actor->canAccessBranch($from) || $actor->canAccessBranch($to), 403);

        if ($from->is($to)) {
            throw ValidationException::withMessages(['to_branch_id' => __('Choose two different branches.')]);
        }

        $transfer = DB::transaction(function () use ($actor, $from, $to, $items, $notes): InventoryTransfer {
            $transfer = new InventoryTransfer;
            $transfer->forceFill([
                'organization_id' => $from->organization_id,
                'transfer_number' => $this->numbers->next(DocumentType::Transfer, $from),
                'from_branch_id' => $from->id,
                'to_branch_id' => $to->id,
                'status' => InventoryTransfer::REQUESTED,
                'requested_by' => $actor->id,
                'requested_at' => now(),
                'notes' => $notes,
            ])->save();

            foreach (collect($items)->sortBy('product_id') as $line) {
                (new InventoryTransferItem)->forceFill([
                    'transfer_id' => $transfer->id,
                    'product_id' => $line['product_id'],
                    'quantity_requested' => $line['quantity'],
                ])->save();
            }

            $this->audit->record('inventory.transfer_requested', $transfer, [], [
                'transfer_number' => $transfer->transfer_number, 'from' => $from->code, 'to' => $to->code, 'lines' => count($items),
            ], branchId: $from->id, actor: $actor);

            return $transfer;
        });

        $this->notifier->transferRequested($transfer, $actor);

        return $transfer;
    }

    public function approve(User $actor, InventoryTransfer $transfer): InventoryTransfer
    {
        $transfer = DB::transaction(function () use ($actor, $transfer): InventoryTransfer {
            $locked = $this->lock($transfer, InventoryTransfer::REQUESTED);
            $this->authorizeSource($actor, $locked, 'transfers.approve');

            // Nobody signs off their own request, except an all-branch owner.
            if ($locked->requested_by === $actor->id && ! $actor->can('branches.access-all')) {
                throw ValidationException::withMessages(['transfer' => __('Another manager must approve your own request.')]);
            }

            $locked->forceFill(['status' => InventoryTransfer::APPROVED, 'approved_by' => $actor->id, 'approved_at' => now()])->save();
            $this->audit->record('inventory.transfer_approved', $locked, ['status' => InventoryTransfer::REQUESTED], ['status' => InventoryTransfer::APPROVED], branchId: $locked->from_branch_id, actor: $actor);

            return $locked;
        });

        $this->notifier->transferDecided($transfer, true, $actor);

        return $transfer;
    }

    public function reject(User $actor, InventoryTransfer $transfer, string $note): InventoryTransfer
    {
        $transfer = DB::transaction(function () use ($actor, $transfer, $note): InventoryTransfer {
            $locked = $this->lock($transfer, InventoryTransfer::REQUESTED);
            $this->authorizeSource($actor, $locked, 'transfers.approve');

            $locked->forceFill(['status' => InventoryTransfer::REJECTED, 'approved_by' => $actor->id, 'approved_at' => now(), 'decision_note' => $note])->save();
            $this->audit->record('inventory.transfer_rejected', $locked, ['status' => InventoryTransfer::REQUESTED], ['status' => InventoryTransfer::REJECTED], $note, branchId: $locked->from_branch_id, actor: $actor);

            return $locked;
        });

        $this->notifier->transferDecided($transfer, false, $actor);

        return $transfer;
    }

    /** The person who asked, or someone who could approve it, may cancel before anything is sent. */
    public function cancel(User $actor, InventoryTransfer $transfer, ?string $note): InventoryTransfer
    {
        return DB::transaction(function () use ($actor, $transfer, $note): InventoryTransfer {
            /** @var InventoryTransfer $locked */
            $locked = InventoryTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [InventoryTransfer::REQUESTED, InventoryTransfer::APPROVED], true)) {
                throw ValidationException::withMessages(['transfer' => __('Only a transfer that has not been sent can be cancelled.')]);
            }

            $allowed = $locked->requested_by === $actor->id
                || ($actor->can('transfers.approve') && $actor->canAccessBranch($locked->from_branch_id));
            abort_unless($allowed, 403);

            $before = $locked->status;
            $locked->forceFill(['status' => InventoryTransfer::CANCELLED, 'decision_note' => $note])->save();
            $this->audit->record('inventory.transfer_cancelled', $locked, ['status' => $before], ['status' => InventoryTransfer::CANCELLED], $note, branchId: $locked->from_branch_id, actor: $actor);

            return $locked;
        });
    }

    /**
     * Takes the stock out of the source. Every line goes unless a smaller quantity is given.
     *
     * @param  array<int|string, int|string>  $quantities  transfer item id => quantity actually sent
     */
    public function release(User $actor, InventoryTransfer $transfer, array $quantities = []): InventoryTransfer
    {
        try {
            $transfer = DB::transaction(function () use ($actor, $transfer, $quantities): InventoryTransfer {
                $locked = $this->lock($transfer, InventoryTransfer::APPROVED);
                $this->authorizeSource($actor, $locked, 'transfers.release');

                $source = Branch::query()->withoutGlobalScopes()->findOrFail($locked->from_branch_id);
                $items = $locked->items()->orderBy('product_id')->get();
                $products = Product::query()->whereIn('id', $items->pluck('product_id'))->get()->keyBy('id');

                $sent = 0;
                foreach ($items as $item) {
                    $quantity = (int) ($quantities[$item->id] ?? $item->quantity_requested);

                    if ($quantity < 0 || $quantity > $item->quantity_requested) {
                        throw ValidationException::withMessages(['items' => __('You cannot send more than was requested.')]);
                    }

                    $item->forceFill(['quantity_released' => $quantity])->save();
                    if ($quantity === 0) {
                        continue;
                    }

                    $movement = $this->inventory->move($actor, $source, $products->get($item->product_id) ?? abort(422), MovementType::TransferOut, -$quantity, $locked, notes: "Transfer {$locked->transfer_number}");
                    $item->forceFill(['unit_cost' => $movement->unit_cost])->save();
                    $sent += $quantity;
                }

                if ($sent === 0) {
                    throw ValidationException::withMessages(['items' => __('Send at least one unit.')]);
                }

                $locked->forceFill(['status' => InventoryTransfer::IN_TRANSIT, 'released_by' => $actor->id, 'released_at' => now()])->save();
                $this->audit->record('inventory.transfer_released', $locked, ['status' => InventoryTransfer::APPROVED], ['status' => InventoryTransfer::IN_TRANSIT, 'units' => $sent], branchId: $locked->from_branch_id, actor: $actor);

                return $locked;
            });
        } catch (InsufficientStockException $e) {
            throw ValidationException::withMessages(['items' => $e->getMessage()]);
        }

        $this->notifier->transferShipped($transfer, $actor);

        return $transfer;
    }

    /**
     * Counts what arrived. A line that came up short needs a note, and flags the whole transfer.
     *
     * @param  array<int|string, array{quantity?: int|string|null, note?: string|null}>  $received  transfer item id => what the destination counted
     */
    public function receive(User $actor, InventoryTransfer $transfer, array $received = []): InventoryTransfer
    {
        $transfer = DB::transaction(function () use ($actor, $transfer, $received): InventoryTransfer {
            $locked = $this->lock($transfer, InventoryTransfer::IN_TRANSIT);
            abort_unless($actor->can('transfers.receive') && $actor->canAccessBranch($locked->to_branch_id), 403);

            $destination = Branch::query()->withoutGlobalScopes()->findOrFail($locked->to_branch_id);
            $items = $locked->items()->where('quantity_released', '>', 0)->orderBy('product_id')->get();
            $products = Product::query()->whereIn('id', $items->pluck('product_id'))->get()->keyBy('id');

            $errors = [];
            $short = false;
            foreach ($items as $item) {
                $quantity = isset($received[$item->id]['quantity']) && $received[$item->id]['quantity'] !== '' ? (int) $received[$item->id]['quantity'] : $item->quantity_released;
                $note = trim((string) ($received[$item->id]['note'] ?? ''));

                if ($quantity < 0 || $quantity > $item->quantity_released) {
                    $errors["received.{$item->id}.quantity"] = __('You cannot receive more than was sent (:sent).', ['sent' => $item->quantity_released]);
                } elseif ($quantity < $item->quantity_released && $note === '') {
                    $errors["received.{$item->id}.note"] = __('Say what happened to the missing units.');
                }
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            foreach ($items as $item) {
                $quantity = isset($received[$item->id]['quantity']) && $received[$item->id]['quantity'] !== '' ? (int) $received[$item->id]['quantity'] : $item->quantity_released;
                $note = trim((string) ($received[$item->id]['note'] ?? ''));

                if ($quantity > 0) {
                    $this->inventory->move($actor, $destination, $products->get($item->product_id) ?? abort(422), MovementType::TransferIn, $quantity, $locked, MovingAverage::round(MovingAverage::num((string) $item->unit_cost), MovingAverage::COST_SCALE), "Transfer {$locked->transfer_number}");
                }

                $isShort = $quantity < $item->quantity_released;
                $short = $short || $isShort;
                $item->forceFill(['quantity_received' => $quantity, 'discrepancy_note' => $isShort ? $note : null])->save();
            }

            $locked->forceFill(['status' => InventoryTransfer::RECEIVED, 'received_by' => $actor->id, 'received_at' => now(), 'has_discrepancy' => $short])->save();
            $this->audit->record('inventory.transfer_received', $locked, ['status' => InventoryTransfer::IN_TRANSIT], ['status' => InventoryTransfer::RECEIVED, 'short' => $short], branchId: $locked->to_branch_id, actor: $actor);

            return $locked;
        });

        $this->notifier->transferReceived($transfer, $actor);

        return $transfer;
    }

    /**
     * Closes a short receipt. The missing units already left the source and never arrived, so the
     * stock figures are right as they stand. If they turn up, record a "found" adjustment.
     */
    public function resolveDiscrepancy(User $actor, InventoryTransfer $transfer, string $note): InventoryTransfer
    {
        abort_unless($actor->can('transfers.approve') && ($actor->canAccessBranch($transfer->from_branch_id) || $actor->canAccessBranch($transfer->to_branch_id)), 403);

        return DB::transaction(function () use ($actor, $transfer, $note): InventoryTransfer {
            $locked = $this->lock($transfer, InventoryTransfer::RECEIVED);

            if (! $locked->has_discrepancy || $locked->discrepancy_resolved_at !== null) {
                throw ValidationException::withMessages(['transfer' => __('There is no open discrepancy on this transfer.')]);
            }

            $locked->forceFill(['discrepancy_resolved_at' => now(), 'discrepancy_resolved_by' => $actor->id, 'resolution_note' => $note])->save();
            $this->audit->record('inventory.transfer_discrepancy_resolved', $locked, [], ['resolution_note' => $note], $note, branchId: $locked->to_branch_id, actor: $actor);

            return $locked;
        });
    }

    private function lock(InventoryTransfer $transfer, string $expected): InventoryTransfer
    {
        /** @var InventoryTransfer $locked */
        $locked = InventoryTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();

        if ($locked->status !== $expected) {
            throw ValidationException::withMessages(['transfer' => __('This transfer has already moved on. Reload the page.')]);
        }

        return $locked;
    }

    /** The sending branch's people decide and send. Permission and branch both have to match. */
    private function authorizeSource(User $actor, InventoryTransfer $transfer, string $permission): void
    {
        abort_unless($actor->can($permission) && $actor->canAccessBranch($transfer->from_branch_id), 403);
    }
}
