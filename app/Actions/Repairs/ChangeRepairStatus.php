<?php

namespace App\Actions\Repairs;

use App\Enums\RepairStatus;
use App\Models\RepairJob;
use App\Models\RepairStatusHistory;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\RepairBilling;
use App\Services\RepairNotifier;
use App\Services\WarrantyService;
use App\Support\RepairWorkflow;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only place a repair job's status changes. Locks the job, checks the
 * transition map and the user's permission, then writes the new status, the
 * history row and the audit entry in one transaction.
 */
class ChangeRepairStatus
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly WarrantyService $warranties,
        private readonly RepairNotifier $notifier,
        private readonly RepairBilling $billing,
    ) {}

    /**
     * @param  RepairStatus  $expectedFrom  status the user saw. A mismatch means someone else changed the job.
     * @param  array<string, mixed>  $options  confirm_name, override_balance, warranty_days (needs warranties.manage)
     */
    public function handle(
        User $actor,
        RepairJob $job,
        RepairStatus $to,
        ?string $remarks = null,
        ?RepairStatus $expectedFrom = null,
        array $options = [],
    ): RepairJob {
        return DB::transaction(function () use ($actor, $job, $to, $remarks, $expectedFrom, $options): RepairJob {
            /** @var RepairJob $locked */
            $locked = RepairJob::query()->whereKey($job->id)->lockForUpdate()->firstOrFail();
            $from = RepairStatus::from($locked->status_code);
            $remarks = filled($remarks) ? trim((string) $remarks) : null;

            if ($expectedFrom !== null && $expectedFrom !== $from) {
                $this->fail('status', __('This job is now ":status". Review it and try again.', ['status' => $from->label()]));
            }
            if (! $from->canMoveTo($to)) {
                $this->fail('status', __('A job that is ":from" cannot move to ":to".', ['from' => $from->label(), 'to' => $to->label()]));
            }
            if (! RepairWorkflow::may($actor, $locked, $from, $to)) {
                abort(403, __('You are not allowed to make this status change.'));
            }
            if ($from->requiresRemarks($to) && $remarks === null) {
                $this->fail('remarks', __('Enter a reason for this change.'));
            }

            if ($to === RepairStatus::AwaitingApproval && ! $locked->diagnoses()->exists()) {
                $this->fail('status', __('Record a diagnosis and estimate before asking for customer approval.'));
            }
            if (in_array($to, [RepairStatus::ReadyForPickup, RepairStatus::Released], true) && $locked->needsReapproval()) {
                $this->fail('status', __('The estimate changed after the customer approved it. Record the customer\'s approval first.'));
            }

            $overrideReason = null;
            if ($to === RepairStatus::Released) {
                $overrideReason = $this->checkRelease($actor, $locked, $remarks, $options);
            }
            if ($to === RepairStatus::Cancelled && $locked->parts()->where('status', 'consumed')->exists()) {
                $this->fail('status', __('Parts were used on this job. Return them to stock or record them as lost before cancelling.'));
            }
            // A cancelled job has nothing to bill. Money already taken has to be refunded first.
            if ($to === RepairStatus::Cancelled) {
                $this->billing->cancel($actor, $locked);
            }

            if ($from === RepairStatus::AwaitingApproval && $to === RepairStatus::InProgress) {
                $locked->approved_estimate = $locked->estimated_cost;
                $locked->diagnoses()->latest('id')->first()
                    ?->forceFill(['customer_approved_at' => Carbon::instance(now()), 'approval_note' => $remarks])->saveQuietly();
            }

            $locked->status_code = $to->value;
            if ($to === RepairStatus::ReadyForPickup && $locked->completed_at === null) {
                $locked->completed_at = Carbon::instance(now());
            }
            if ($to === RepairStatus::Released) {
                $locked->released_at = Carbon::instance(now());
            }
            // The passcode is no longer needed once the device leaves or the job ends.
            if (in_array($to, [RepairStatus::Released, RepairStatus::Cancelled], true)) {
                $locked->device_passcode = null;
            }
            $locked->saveQuietly();

            (new RepairStatusHistory([
                'branch_id' => $locked->branch_id,
                'repair_job_id' => $locked->id,
                'previous_status' => $from->value,
                'new_status' => $to->value,
                'changed_by' => $actor->id,
                'remarks' => $remarks !== null ? mb_substr($remarks, 0, 500) : null,
            ]))->forceFill(['organization_id' => $locked->organization_id])->save();

            if ($to === RepairStatus::Released) {
                $this->billing->complete($locked);
                $days = isset($options['warranty_days']) && $actor->can('warranties.manage') ? (int) $options['warranty_days'] : null;
                $this->warranties->issue($locked, $days);
            }

            $this->audit->record(
                'repair_job.status_changed',
                $locked,
                ['status_code' => $from->value],
                array_filter(['status_code' => $to->value, 'balance_override' => $overrideReason !== null ? $locked->balance : null]),
                $overrideReason ?? $remarks,
                actor: $actor,
            );

            DB::afterCommit(fn () => $this->notifier->statusChanged($locked, $from, $to, $actor));

            return $locked;
        });
    }

    /**
     * Release rules: the customer must be named, and the balance paid unless
     * a user with the override permission gives a reason.
     *
     * @param  array<string, mixed>  $options
     * @return string|null the override reason when the balance was waived
     */
    private function checkRelease(User $actor, RepairJob $job, ?string $remarks, array $options): ?string
    {
        $customer = $job->customer()->firstOrFail();

        if (mb_strtolower(trim((string) ($options['confirm_name'] ?? ''))) !== mb_strtolower(trim($customer->full_name))) {
            $this->fail('confirm_name', __('Type the customer\'s full name to confirm the handover.'));
        }

        if (bccomp($job->balance, '0', 2) <= 0) {
            return null;
        }

        if (empty($options['override_balance']) || ! $actor->can('repairs.override-balance')) {
            $this->fail('status', __('The balance of :amount must be paid before release.', ['amount' => $job->balance]));
        }
        if ($remarks === null) {
            $this->fail('remarks', __('Enter the reason for releasing with an unpaid balance.'));
        }

        return $remarks;
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
