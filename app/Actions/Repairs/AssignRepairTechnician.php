<?php

namespace App\Actions\Repairs;

use App\Enums\RepairStatus;
use App\Models\RepairJob;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\RepairNotifier;
use App\Support\Technicians;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Assigns, changes or clears the technician of an open repair job. */
class AssignRepairTechnician
{
    public function __construct(private readonly AuditLogger $audit, private readonly RepairNotifier $notifier) {}

    public function handle(User $actor, RepairJob $job, ?int $technicianId): RepairJob
    {
        abort_unless($actor->can('repairs.assign'), 403);

        return DB::transaction(function () use ($actor, $job, $technicianId): RepairJob {
            /** @var RepairJob $locked */
            $locked = RepairJob::query()->whereKey($job->id)->lockForUpdate()->firstOrFail();

            if (RepairStatus::from($locked->status_code)->isTerminal()) {
                throw ValidationException::withMessages(['technician_id' => __('A finished job cannot be reassigned.')]);
            }

            $technician = null;
            if ($technicianId !== null) {
                $technician = Technicians::forBranch($locked->branch_id, $locked->organization_id)->whereKey($technicianId)->first();
                if ($technician === null) {
                    throw ValidationException::withMessages(['technician_id' => __('Choose an active technician assigned to this branch.')]);
                }
            }

            if ($locked->technician_id === $technician?->id) {
                return $locked;
            }

            $previous = $locked->technician_id;
            $locked->technician_id = $technician?->id;
            $locked->saveQuietly();

            $this->audit->record(
                $technician ? 'repair_job.assigned' : 'repair_job.unassigned',
                $locked,
                ['technician_id' => $previous],
                ['technician_id' => $technician?->id],
                actor: $actor,
            );

            if ($technician !== null) {
                DB::afterCommit(fn () => $this->notifier->assigned($locked, $actor));
            }

            return $locked;
        });
    }
}
