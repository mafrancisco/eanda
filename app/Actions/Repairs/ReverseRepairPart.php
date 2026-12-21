<?php

namespace App\Actions\Repairs;

use App\Enums\MovementType;
use App\Models\Branch;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\RepairJob;
use App\Models\RepairPart;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\InventoryService;
use App\Services\RepairTotals;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Returns a part that was recorded by mistake, or came back unused, to the shelf. The original
 * ledger line stays. A new line puts the units back at the cost they left at.
 */
class ReverseRepairPart
{
    public function __construct(
        private readonly InventoryService $inventory,
        private readonly RepairTotals $totals,
        private readonly AuditLogger $audit,
    ) {}

    public function handle(User $actor, RepairJob $job, RepairPart $part, string $reason): RepairPart
    {
        return DB::transaction(function () use ($actor, $job, $part, $reason): RepairPart {
            /** @var RepairJob $locked */
            $locked = RepairJob::query()->whereKey($job->id)->lockForUpdate()->firstOrFail();
            /** @var RepairPart $line */
            $line = RepairPart::query()->where('repair_job_id', $locked->id)->whereKey($part->id)->lockForUpdate()->firstOrFail();

            if ($line->status !== 'consumed') {
                throw ValidationException::withMessages(['part' => __('This part has already been returned.')]);
            }

            $original = InventoryMovement::query()->withoutGlobalScopes()->findOrFail($line->inventory_movement_id);
            $branch = Branch::query()->withoutGlobalScopes()->findOrFail($locked->branch_id);
            $product = Product::query()->withTrashed()->findOrFail($line->product_id);

            $this->inventory->move(
                $actor, $branch, $product, MovementType::RepairReversal, (int) $line->quantity, $line,
                (string) $original->unit_cost, "Returned from job {$locked->tracking_number}: {$reason}",
            );

            $line->forceFill(['status' => 'reversed', 'reversed_by' => $actor->id, 'reversal_reason' => $reason])->save();
            $this->audit->record('repair_part.reversed', $line, ['status' => 'consumed'], ['status' => 'reversed'], $reason, branchId: $locked->branch_id, actor: $actor);

            $this->totals->refresh($locked);

            return $line;
        });
    }
}
