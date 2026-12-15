<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RepairWarranty extends Model
{
    use Auditable, BelongsToBranch, BelongsToOrganization;

    protected $table = 'repair_warranties';

    protected $fillable = ['branch_id', 'repair_job_id', 'original_repair_job_id', 'device_id', 'start_date', 'end_date', 'coverage', 'conditions', 'status', 'voided_reason'];

    protected function casts(): array
    {
        return ['start_date' => 'date', 'end_date' => 'date'];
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
