<?php

namespace App\Actions\Repairs;

use App\Models\RepairJob;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Corrects intake details on an open job. Money, status, technician and passcode have their
 * own actions and are not editable here. Device fields are saved on the device record.
 */
class UpdateRepairDetails
{
    private const JOB_FIELDS = ['reported_problem', 'device_condition', 'physical_damage', 'accessories_received', 'priority'];

    private const DEVICE_FIELDS = ['imei', 'serial_number', 'color'];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $data  validated input
     * @return bool whether anything changed
     */
    public function handle(User $actor, RepairJob $job, array $data): bool
    {
        return DB::transaction(function () use ($actor, $job, $data): bool {
            /** @var RepairJob $locked */
            $locked = RepairJob::query()->whereKey($job->id)->lockForUpdate()->firstOrFail();
            $device = $locked->device;

            $old = [];
            $new = [];

            foreach (self::JOB_FIELDS as $field) {
                $this->diff($locked, $field, $data, $old, $new, $field);
            }

            if (array_key_exists('estimated_completion_at', $data)) {
                $before = $locked->estimated_completion_at?->toDateString();
                $after = filled($data['estimated_completion_at']) ? (string) $data['estimated_completion_at'] : null;
                if ($before !== $after) {
                    $old['estimated_completion_at'] = $before;
                    $new['estimated_completion_at'] = $after;
                    $locked->estimated_completion_at = $after !== null ? Carbon::parse($after) : null;
                }
            }

            foreach (self::DEVICE_FIELDS as $field) {
                $this->diff($device, $field, $data, $old, $new, "device.{$field}");
            }

            if ($new === []) {
                return false;
            }

            $locked->saveQuietly();
            $device->saveQuietly();

            $this->audit->record('repair_job.details_updated', $locked, $old, $new, actor: $actor);

            return true;
        });
    }

    /**
     * Sets the attribute when the input differs, and records the old and new value.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    private function diff(Model $model, string $field, array $data, array &$old, array &$new, string $label): void
    {
        if (! array_key_exists($field, $data)) {
            return;
        }

        $before = $model->getAttribute($field);
        $after = filled($data[$field]) ? (string) $data[$field] : null;

        if ($before === $after) {
            return;
        }

        $old[$label] = $before;
        $new[$label] = $after;
        $model->setAttribute($field, $after);
    }
}
