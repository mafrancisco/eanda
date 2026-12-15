<?php

namespace App\Actions\Repairs;

use App\Models\RepairDiagnosis;
use App\Models\RepairJob;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\RepairTotals;
use Illuminate\Support\Facades\DB;

/** Records a diagnosis entry. A new estimate replaces the job estimate and, after approval, asks for re-approval. */
class AddRepairDiagnosis
{
    public function __construct(private readonly RepairTotals $totals, private readonly AuditLogger $audit) {}

    /** @param  array<string, mixed>  $data */
    public function handle(User $actor, RepairJob $job, array $data): RepairDiagnosis
    {
        return DB::transaction(function () use ($actor, $job, $data): RepairDiagnosis {
            /** @var RepairJob $locked */
            $locked = RepairJob::query()->whereKey($job->id)->lockForUpdate()->firstOrFail();

            $entry = new RepairDiagnosis([
                'branch_id' => $locked->branch_id,
                'repair_job_id' => $locked->id,
                'technician_id' => $actor->id,
                'diagnosis' => (string) $data['diagnosis'],
                'procedure_notes' => $data['procedure_notes'] ?? null,
                'recommended_action' => $data['recommended_action'] ?? null,
                'estimated_cost' => $data['estimated_cost'] ?? null,
            ]);
            $entry->forceFill(['organization_id' => $locked->organization_id])->save();

            $estimate = isset($data['estimated_cost']) ? (string) $data['estimated_cost'] : null;
            /** @var numeric-string $current */
            $current = (string) $locked->estimated_cost;
            if ($estimate !== null && is_numeric($estimate) && bccomp($estimate, $current, 2) !== 0) {
                $previous = $locked->estimated_cost;
                $locked->estimated_cost = $estimate;
                $locked->saveQuietly();
                $this->totals->refresh($locked);

                $this->audit->record(
                    'repair_job.estimate_changed', $locked,
                    ['estimated_cost' => $previous], ['estimated_cost' => $locked->estimated_cost],
                    $locked->needsReapproval() ? 'Customer re-approval required' : null,
                    actor: $actor,
                );
            }

            return $entry;
        });
    }
}
