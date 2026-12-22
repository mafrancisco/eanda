<?php

namespace App\Services;

use App\Models\RepairJob;
use Illuminate\Support\Facades\DB;

/**
 * Sums for the repair screens, and the hook that keeps the job's bill current.
 *
 * Until a charge line exists the customer owes the estimate. Once charges are recorded (labor,
 * additional charges, parts used) they are the bill. RepairBilling turns that into the job's
 * transaction, and the balance is what is left after payments, never below zero.
 */
class RepairTotals
{
    public function __construct(private readonly RepairBilling $billing) {}

    /** @return numeric-string */
    public function charges(RepairJob $job): string
    {
        /** @var numeric-string $total */
        $total = (string) DB::table('repair_labor')->where('repair_job_id', $job->id)->selectRaw('COALESCE(SUM(amount), 0) as total')->value('total');

        return $total;
    }

    /**
     * Parts used on the job at their selling price. Parts returned to stock do not count.
     *
     * @return numeric-string
     */
    public function parts(RepairJob $job): string
    {
        /** @var numeric-string $total */
        $total = (string) DB::table('repair_parts')->where('repair_job_id', $job->id)->where('status', 'consumed')
            ->selectRaw('COALESCE(SUM(quantity * unit_price), 0) as total')->value('total');

        return bcadd($total, '0', 2);
    }

    /**
     * Rebuilds the job's bill and refreshes what was paid and what is owed. Call inside the transaction
     * that changed the charges, parts or estimate, with the job locked.
     */
    public function refresh(RepairJob $job): RepairJob
    {
        $this->billing->sync($job);

        return $job;
    }
}
