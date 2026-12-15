<?php

namespace App\Actions\Repairs;

use App\Models\Branch;
use App\Models\RepairJob;
use App\Models\RepairWarranty;
use App\Models\User;
use App\Services\RepairIntakeService;
use App\Services\WarrantyService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Opens a new repair job for a covered warranty. The job is linked to the
 * original, starts with no charge and carries no warranty of its own.
 */
class CreateWarrantyClaim
{
    public function __construct(private readonly WarrantyService $warranties, private readonly RepairIntakeService $intake) {}

    /** @param  array<string, mixed>  $data */
    public function handle(User $actor, RepairWarranty $warranty, Branch $branch, array $data): RepairJob
    {
        abort_unless($actor->can('repairs.create') && $actor->can('warranties.lookup'), 403);
        abort_unless($actor->canAccessBranch($branch), 404);

        return DB::transaction(function () use ($actor, $warranty, $branch, $data): RepairJob {
            // Serialize concurrent claims on one warranty.
            RepairWarranty::query()->whereKey($warranty->id)->lockForUpdate()->firstOrFail();

            $state = $this->warranties->state($warranty, now($branch->organization->timezone)->toDateString());
            if ($state['state'] !== 'covered') {
                throw ValidationException::withMessages(['warranty' => __('This warranty is :state.', ['state' => $state['state']])]);
            }
            if ($this->warranties->hasOpenClaim($warranty)) {
                throw ValidationException::withMessages(['warranty' => __('A claim for this warranty is already open.')]);
            }

            $original = RepairJob::query()->findOrFail($warranty->repair_job_id);

            return $this->intake->receive($actor, $branch, [
                'customer_mode' => 'existing',
                'customer_id' => $original->customer_id,
                'device_mode' => 'existing',
                'device_id' => $warranty->device_id,
                'reported_problem' => $data['reported_problem'],
                'device_condition' => $data['device_condition'] ?? null,
                'priority' => $data['priority'] ?? 'normal',
                'estimated_cost' => '0.00',
                'original_repair_job_id' => $original->id,
                'warranty_days' => 0,
            ]);
        });
    }
}
