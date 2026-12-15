<?php

namespace App\Actions\Repairs;

use App\Models\RepairDiagnosis;
use App\Models\RepairJob;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Records that the customer accepted a changed estimate. */
class ApproveEstimateChange
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function handle(User $actor, RepairJob $job, string $note): void
    {
        DB::transaction(function () use ($actor, $job, $note): void {
            /** @var RepairJob $locked */
            $locked = RepairJob::query()->whereKey($job->id)->lockForUpdate()->firstOrFail();

            if (! $locked->needsReapproval()) {
                throw ValidationException::withMessages(['note' => __('The estimate has not changed since the customer approved it.')]);
            }

            $previous = $locked->approved_estimate;
            $locked->approved_estimate = $locked->estimated_cost;
            $locked->saveQuietly();

            RepairDiagnosis::query()->where('repair_job_id', $locked->id)->latest('id')->first()
                ?->forceFill(['customer_approved_at' => Carbon::instance(now()), 'approval_note' => $note])->saveQuietly();

            $this->audit->record(
                'repair_job.estimate_reapproved', $locked,
                ['approved_estimate' => $previous], ['approved_estimate' => $locked->approved_estimate],
                $note, actor: $actor,
            );
        });
    }
}
