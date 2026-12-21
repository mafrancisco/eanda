<?php

namespace App\Actions\Repairs;

use App\Enums\MovementType;
use App\Exceptions\InsufficientStockException;
use App\Models\Branch;
use App\Models\Product;
use App\Models\RepairJob;
use App\Models\RepairPart;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\RepairTotals;
use App\Support\MovingAverage;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Uses a spare part on a job. The branch stock is deducted in the same transaction, so a part
 * that is not on the shelf is never billed. The price comes from the catalog. Changing it needs
 * prices.override, and a warranty claim is always free of charge.
 */
class RecordRepairPart
{
    public function __construct(private readonly InventoryService $inventory, private readonly RepairTotals $totals) {}

    /** @param  array{product_id: int, quantity: int, unit_price?: string|null, allow_negative?: bool|null}  $data */
    public function handle(User $actor, RepairJob $job, array $data): RepairPart
    {
        try {
            return DB::transaction(function () use ($actor, $job, $data): RepairPart {
                // The job is locked before the stock row, always in that order.
                /** @var RepairJob $locked */
                $locked = RepairJob::query()->whereKey($job->id)->lockForUpdate()->firstOrFail();

                $product = Product::query()->where('is_active', true)->find((int) $data['product_id'])
                    ?? throw ValidationException::withMessages(['product_id' => __('Choose an active product.')]);
                $quantity = (int) $data['quantity'];

                if ($locked->original_repair_job_id !== null) {
                    $price = '0.00';
                } else {
                    /** @var numeric-string $catalog */
                    $catalog = (string) $product->selling_price;
                    /** @var numeric-string $price */
                    $price = bcadd(MovingAverage::num((string) ($data['unit_price'] ?? $catalog)), '0', 2);
                    if (bccomp($price, $catalog, 2) !== 0 && ! $actor->can('prices.override')) {
                        throw ValidationException::withMessages(['unit_price' => __('You cannot change the catalog price.')]);
                    }
                }

                $branch = Branch::query()->withoutGlobalScopes()->findOrFail($locked->branch_id);

                $part = new RepairPart([
                    'branch_id' => $locked->branch_id,
                    'repair_job_id' => $locked->id,
                    'product_id' => $product->id,
                    'quantity' => $quantity,
                    'unit_cost' => '0.00',
                    'unit_price' => $price,
                    'status' => 'consumed',
                    'recorded_by' => $actor->id,
                ]);
                $part->forceFill(['organization_id' => $locked->organization_id])->save();

                $movement = $this->inventory->move(
                    $actor, $branch, $product, MovementType::RepairConsumption, -$quantity, $part,
                    notes: "Job {$locked->tracking_number}", allowNegative: (bool) ($data['allow_negative'] ?? false),
                );

                // The cost is whatever the stock was worth when it left the shelf.
                $part->forceFill([
                    'inventory_movement_id' => $movement->id,
                    'unit_cost' => bcadd(MovingAverage::num((string) $movement->unit_cost), '0', 2),
                ])->save();

                $this->totals->refresh($locked);

                return $part;
            });
        } catch (InsufficientStockException $e) {
            throw ValidationException::withMessages(['quantity' => $e->getMessage()]);
        }
    }
}
