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
 * @property int $technician_id
 * @property Carbon $created_at
 * @property Carbon|null $customer_approved_at
 * @property string|null $approval_note
 */
class RepairDiagnosis extends Model
{
    use Auditable, BelongsToBranch, BelongsToOrganization;

    protected $table = 'repair_diagnoses';

    protected $fillable = ['branch_id', 'repair_job_id', 'technician_id', 'diagnosis', 'procedure_notes', 'recommended_action', 'estimated_cost', 'customer_approved_at', 'approval_note'];

    protected function casts(): array
    {
        return ['estimated_cost' => 'decimal:2', 'customer_approved_at' => 'datetime'];
    }

    /** @return BelongsTo<RepairJob, $this> */
    public function repairJob(): BelongsTo
    {
        return $this->belongsTo(RepairJob::class);
    }
}
