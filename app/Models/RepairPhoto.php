<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RepairPhoto extends Model
{
    use Auditable, BelongsToBranch, BelongsToOrganization;

    protected $fillable = ['branch_id', 'repair_job_id', 'path', 'original_name', 'mime', 'size', 'caption', 'stage', 'uploaded_by'];

    /** @return BelongsTo<RepairJob, $this> */
    public function repairJob(): BelongsTo
    {
        return $this->belongsTo(RepairJob::class);
    }
}
