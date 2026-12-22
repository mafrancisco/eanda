<?php

namespace App\Services;

use App\Models\RepairJob;
use App\Models\RepairWarranty;
use App\Models\User;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Warranty rules. Stored status is active or voided. "Covered" and
 * "expired" are derived from the end date, so nothing needs a nightly job.
 * A warranty covers the repair through its end date, inclusive.
 */
class WarrantyService
{
    public function __construct(private readonly SettingsService $settings, private readonly AuditLogger $audit) {}

    /** Warranty days for a job: the longest service warranty on its charges, else the job's own period. */
    public function daysFor(RepairJob $job): int
    {
        $service = DB::table('repair_labor')
            ->join('services', 'services.id', '=', 'repair_labor.service_id')
            ->where('repair_labor.repair_job_id', $job->id)
            ->whereNotNull('services.warranty_days')
            ->max('services.warranty_days');

        return (int) ($service ?? $job->warranty_days);
    }

    /** Creates the warranty for a job being released. Returns null when the period is zero. */
    public function issue(RepairJob $job, ?int $days = null): ?RepairWarranty
    {
        $days ??= $this->daysFor($job);

        if ($days <= 0) {
            return null;
        }

        $organization = $job->organization()->firstOrFail();
        $start = Carbon::today($organization->timezone);

        $warranty = new RepairWarranty([
            'branch_id' => $job->branch_id,
            'repair_job_id' => $job->id,
            'original_repair_job_id' => $job->original_repair_job_id,
            'device_id' => $job->device_id,
            'start_date' => $start->toDateString(),
            'end_date' => $start->copy()->addDays($days)->toDateString(),
            'coverage' => (string) $this->settings->get($organization, 'operations.warranty_coverage', ''),
            'conditions' => $this->settings->get($organization, 'operations.warranty_conditions'),
            'status' => 'active',
        ]);
        $warranty->forceFill(['organization_id' => $job->organization_id])->save();

        return $warranty;
    }

    /**
     * @return array{state: 'covered'|'expired'|'voided', days_remaining: int|null}
     */
    public function state(RepairWarranty $warranty, string $today): array
    {
        if ($warranty->status === 'voided') {
            return ['state' => 'voided', 'days_remaining' => null];
        }

        $end = $warranty->end_date->toDateString();

        return $end >= $today
            ? ['state' => 'covered', 'days_remaining' => (int) Carbon::parse($today)->diffInDays(Carbon::parse($end))]
            : ['state' => 'expired', 'days_remaining' => null];
    }

    /** Whether a claim for this warranty is already being worked on. */
    public function hasOpenClaim(RepairWarranty $warranty): bool
    {
        return RepairJob::query()
            ->where('original_repair_job_id', $warranty->repair_job_id)
            ->whereNotIn('status_code', ['released', 'cancelled', 'unrepairable'])
            ->exists();
    }

    /**
     * Warranties matching a tracking number, IMEI, serial number or customer phone.
     * Only warranties in branches the user can access are found.
     *
     * @return Collection<int, RepairWarranty>
     */
    public function lookup(string $term): Collection
    {
        $term = trim($term);
        $phone = PhoneNumber::normalize($term);

        return RepairWarranty::query()
            ->with(['repairJob.customer', 'repairJob.branch', 'device'])
            ->where(function ($q) use ($term, $phone) {
                $q->whereHas('repairJob', function ($job) use ($term, $phone) {
                    $job->where('tracking_number', $term);
                    if (strlen($phone) >= 7) {
                        $job->orWhereHas('customer', fn ($c) => $c->where('phone_normalized', $phone));
                    }
                })->orWhereHas('device', fn ($d) => $d->where('imei', $term)->orWhere('serial_number', $term));
            })
            ->orderByDesc('end_date')
            ->limit(20)
            ->get();
    }

    /** Last four characters only, so the audit trail does not keep full phone numbers or IMEIs. */
    public function maskTerm(string $term): string
    {
        $term = trim($term);

        return preg_match('/^[A-Z0-9]+-RJ-\d{6}-\d+$/i', $term) === 1 ? $term : '•••'.mb_substr($term, -4);
    }

    public function void(User $actor, RepairWarranty $warranty, string $reason): void
    {
        if ($warranty->status === 'voided') {
            throw ValidationException::withMessages(['reason' => __('This warranty is already void.')]);
        }

        DB::transaction(function () use ($actor, $warranty, $reason): void {
            $warranty->forceFill(['status' => 'voided', 'voided_reason' => $reason])->saveQuietly();
            $this->audit->record('warranty.voided', $warranty, ['status' => 'active'], ['status' => 'voided'], $reason, actor: $actor);
        });
    }

    public function extend(User $actor, RepairWarranty $warranty, int $days, string $reason): void
    {
        if ($warranty->status === 'voided') {
            throw ValidationException::withMessages(['days' => __('A void warranty cannot be extended.')]);
        }

        DB::transaction(function () use ($actor, $warranty, $days, $reason): void {
            $previous = $warranty->end_date->toDateString();
            $warranty->end_date = $warranty->end_date->copy()->addDays($days);
            // The new end date earns its own reminder.
            $warranty->reminder_sent_at = null;
            $warranty->saveQuietly();
            $this->audit->record(
                'warranty.extended', $warranty,
                ['end_date' => $previous], ['end_date' => $warranty->end_date->toDateString()],
                $reason, actor: $actor,
            );
        });
    }
}
