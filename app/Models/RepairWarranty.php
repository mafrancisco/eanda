<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $repair_job_id
 * @property int $device_id
 * @property Carbon $start_date
 * @property Carbon $end_date
 * @property string $status
 * @property string $coverage
 * @property string|null $conditions
 * @property string|null $voided_reason
 * @property Carbon|null $reminder_sent_at
 */
class RepairWarranty extends Model
{
    use Auditable, BelongsToBranch, BelongsToOrganization;

    protected $table = 'repair_warranties';

    protected $fillable = ['branch_id', 'repair_job_id', 'original_repair_job_id', 'device_id', 'start_date', 'end_date', 'coverage', 'conditions', 'status', 'voided_reason'];

    protected function casts(): array
    {
        return ['start_date' => 'date', 'end_date' => 'date', 'reminder_sent_at' => 'datetime'];
    }

    /** @return BelongsTo<RepairJob, $this> */
    public function repairJob(): BelongsTo
    {
        return $this->belongsTo(RepairJob::class);
    }

    /** @return BelongsTo<Device, $this> */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}
