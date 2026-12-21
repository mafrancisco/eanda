<?php

namespace App\Services;

use App\Models\RepairJob;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the cached balance of a repair job in step with its charges.
 *
 * Until a charge line exists the customer owes the estimate. Once charges are
 * recorded (labor, additional charges, parts used) they are the bill. The balance
 * is that amount minus the down payment, never below zero. Payments join this in 4b.
 */
class RepairTotals
{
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

    /** Recomputes and stores the balance. Call inside the transaction that changed the charges or estimate. */
    public function refresh(RepairJob $job): RepairJob
    {
        $charges = bcadd($this->charges($job), $this->parts($job), 2);
        /** @var numeric-string $estimate */
        $estimate = (string) $job->estimated_cost;
        /** @var numeric-string $downPayment */
        $downPayment = (string) $job->down_payment;
        $billable = bccomp($charges, '0', 2) > 0 ? $charges : $estimate;
        $balance = bcsub($billable, $downPayment, 2);

        $job->balance = bccomp($balance, '0', 2) < 0 ? '0.00' : $balance;
        $job->saveQuietly();

        return $job;
    }
}
