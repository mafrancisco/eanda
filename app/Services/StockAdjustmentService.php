<?php

namespace App\Services;

use App\Enums\AdjustmentReason;
use App\Enums\DocumentType;
use App\Exceptions\InsufficientStockException;
use App\Models\Branch;
use App\Models\InventoryAdjustment;
use App\Models\InventoryAdjustmentItem;
use App\Models\Product;
use App\Models\User;
use App\Support\MovingAverage;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stock changes with a reason. Reasons that remove or return stock (internal use, damaged,
 * returns) post at once. Lost, found and correction wait for a manager, and stock only moves
 * when it is approved. Either way an adjustment document stands behind every ledger line.
 */
class StockAdjustmentService
{
    public function __construct(
        private readonly InventoryService $inventory,
        private readonly DocumentNumberService $numbers,
        private readonly AuditLogger $audit,
        private readonly StockNotifier $notifier,
    ) {}

    /**
     * @param  list<array{product_id: int, quantity: int, unit_cost?: string|null}>  $items  quantity is positive, except a correction where the sign is the direction
     */
    public function record(User $actor, Branch $branch, AdjustmentReason $reason, array $items, ?string $notes): InventoryAdjustment
    {
        abort_unless($actor->can($reason->permission()), 403);

        try {
            $adjustment = DB::transaction(function () use ($actor, $branch, $reason, $items, $notes): InventoryAdjustment {
                $adjustment = new InventoryAdjustment;
                $adjustment->forceFill([
                    'organization_id' => $branch->organization_id,
                    'branch_id' => $branch->id,
                    'adjustment_number' => $this->numbers->next(DocumentType::Adjustment, $branch),
                    'reason' => $reason,
                    'status' => InventoryAdjustment::PENDING,
                    'requested_by' => $actor->id,
                    'notes' => $notes,
                ])->save();

                foreach (collect($items)->sortBy('product_id') as $line) {
                    $change = $reason->direction() === 0 ? (int) $line['quantity'] : $reason->direction() * abs((int) $line['quantity']);

                    $item = new InventoryAdjustmentItem;
                    $item->forceFill([
                        'adjustment_id' => $adjustment->id,
                        'product_id' => $line['product_id'],
                        'quantity_change' => $change,
                        'unit_cost' => $line['unit_cost'] ?? 0,
                    ])->save();
                }

                $this->audit->record('inventory.adjustment_requested', $adjustment, [], [
                    'adjustment_number' => $adjustment->adjustment_number,
                    'reason' => $reason->value,
                    'lines' => count($items),
                ], branchId: $branch->id, actor: $actor);

                if (! $reason->requiresApproval()) {
                    $this->post($actor, $adjustment, approver: $actor);
                }

                return $adjustment;
            });
        } catch (InsufficientStockException $e) {
            throw ValidationException::withMessages(['items' => $e->getMessage()]);
        }

        if ($adjustment->status === InventoryAdjustment::PENDING) {
            $this->notifier->adjustmentPending($adjustment, $actor);
        }

        return $adjustment;
    }

    public function approve(User $actor, InventoryAdjustment $adjustment): InventoryAdjustment
    {
        abort_unless($actor->can('inventory.adjust-approve'), 403);

        try {
            return DB::transaction(function () use ($actor, $adjustment): InventoryAdjustment {
                $locked = $this->lockPending($adjustment);

                // Nobody signs off their own request, except an all-branch owner.
                if ($locked->requested_by === $actor->id && ! $actor->can('branches.access-all')) {
                    throw ValidationException::withMessages(['adjustment' => __('Another manager must approve your own request.')]);
                }

                return $this->post($actor, $locked, approver: $actor);
            });
        } catch (InsufficientStockException $e) {
            throw ValidationException::withMessages(['adjustment' => $e->getMessage()]);
        }
    }

    public function reject(User $actor, InventoryAdjustment $adjustment, string $note): InventoryAdjustment
    {
        abort_unless($actor->can('inventory.adjust-approve'), 403);

        return DB::transaction(function () use ($actor, $adjustment, $note): InventoryAdjustment {
            $locked = $this->lockPending($adjustment);

            $locked->forceFill([
                'status' => InventoryAdjustment::REJECTED,
                'approved_by' => $actor->id,
                'approved_at' => now(),
                'decision_note' => $note,
            ])->save();

            $this->audit->record('inventory.adjustment_rejected', $locked, ['status' => InventoryAdjustment::PENDING], ['status' => InventoryAdjustment::REJECTED], $note, branchId: $locked->branch_id, actor: $actor);

            return $locked;
        });
    }

    private function lockPending(InventoryAdjustment $adjustment): InventoryAdjustment
    {
        /** @var InventoryAdjustment $locked */
        $locked = InventoryAdjustment::query()->whereKey($adjustment->id)->lockForUpdate()->firstOrFail();

        if ($locked->status !== InventoryAdjustment::PENDING) {
            throw ValidationException::withMessages(['adjustment' => __('This adjustment was already decided.')]);
        }

        return $locked;
    }

    /** Writes the ledger lines and marks the adjustment approved. Runs inside the caller's transaction. */
    private function post(User $actor, InventoryAdjustment $adjustment, User $approver): InventoryAdjustment
    {
        $branch = Branch::query()->withoutGlobalScopes()->findOrFail($adjustment->branch_id);
        $reason = $adjustment->reason;
        $items = $adjustment->items()->orderBy('product_id')->get();
        $products = Product::query()->whereIn('id', $items->pluck('product_id'))->get()->keyBy('id');

        foreach ($items as $item) {
            $product = $products->get($item->product_id) ?? abort(422);
            $quantity = (int) $item->quantity_change;

            // A line that adds stock without a cost comes in at the branch's current average cost.
            $given = (string) $item->unit_cost;
            $cost = $quantity > 0 ? (bccomp(MovingAverage::num($given), '0', 4) > 0 ? $given : $this->inventory->averageCost($branch, $product)) : null;

            $movement = $this->inventory->move($actor, $branch, $product, $reason->movementType($quantity), $quantity, $adjustment, $cost, "Adjustment {$adjustment->adjustment_number}: {$reason->label()}");

            $item->forceFill(['unit_cost' => $movement->unit_cost])->save();
        }

        $before = $adjustment->status;
        $adjustment->forceFill(['status' => InventoryAdjustment::APPROVED, 'approved_by' => $approver->id, 'approved_at' => now()])->save();

        $this->audit->record('inventory.adjustment_posted', $adjustment, ['status' => $before], ['status' => InventoryAdjustment::APPROVED, 'lines' => $items->count()], branchId: $branch->id, actor: $actor);

        return $adjustment;
    }
}
