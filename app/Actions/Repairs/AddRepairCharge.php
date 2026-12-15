<?php

namespace App\Actions\Repairs;

use App\Models\RepairJob;
use App\Models\RepairLabor;
use App\Models\Service;
use App\Models\User;
use App\Services\RepairTotals;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Adds a labor line from the service catalog, or a custom or additional charge.
 * Catalog lines use the service price. Changing it needs prices.override.
 * Custom and additional charges need repairs.custom-charges.
 */
class AddRepairCharge
{
    public function __construct(private readonly RepairTotals $totals) {}

    /** @param  array<string, mixed>  $data */
    public function handle(User $actor, RepairJob $job, array $data): RepairLabor
    {
        return DB::transaction(function () use ($actor, $job, $data): RepairLabor {
            /** @var RepairJob $locked */
            $locked = RepairJob::query()->whereKey($job->id)->lockForUpdate()->firstOrFail();

            $kind = $data['kind'];
            $service = ! empty($data['service_id']) && $kind === 'labor'
                ? Service::query()->where('is_active', true)->find((int) $data['service_id'])
                : null;

            if (! empty($data['service_id']) && $service === null) {
                $this->fail('service_id', __('Choose an active service.'));
            }

            if ($service === null) {
                if (! $actor->can('repairs.custom-charges')) {
                    $this->fail('service_id', __('You can only add services from the catalog.'));
                }
                if (blank($data['description'] ?? null)) {
                    $this->fail('description', __('Describe the charge.'));
                }
                if (blank($data['amount'] ?? null)) {
                    $this->fail('amount', __('Enter the amount.'));
                }
                $description = trim((string) $data['description']);
                $amount = (string) $data['amount'];
            } else {
                /** @var numeric-string $price */
                $price = (string) $service->standard_price;
                /** @var numeric-string $amount */
                $amount = (string) ($data['amount'] ?? $price);
                if (bccomp($amount, $price, 2) !== 0 && ! $actor->can('prices.override')) {
                    $this->fail('amount', __('You cannot change the catalog price.'));
                }
                $description = filled($data['description'] ?? null) ? trim((string) $data['description']) : $service->name;
            }

            $line = new RepairLabor([
                'branch_id' => $locked->branch_id,
                'repair_job_id' => $locked->id,
                'service_id' => $service?->id,
                'description' => $description,
                'amount' => $amount,
                'kind' => $kind,
                'technician_id' => $actor->can('repairs.work-status') ? $actor->id : $locked->technician_id,
            ]);
            $line->forceFill(['organization_id' => $locked->organization_id])->save();

            $this->totals->refresh($locked);

            return $line;
        });
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
