<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToOrganization;
use Database\Factories\CustomerFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property int $organization_id
 * @property string $customer_code
 * @property string $full_name
 * @property string $phone_normalized
 * @property int|null $created_by
 * @property int $repair_jobs_count only when loaded with withCount
 */
class Customer extends Model
{
    /** @use HasFactory<CustomerFactory> */
    use Auditable, BelongsToOrganization, HasFactory, SoftDeletes;

    protected $fillable = ['customer_code', 'full_name', 'phone', 'phone_normalized', 'email', 'address', 'notes', 'created_by'];

    /** @return HasMany<Device, $this> */
    public function devices(): HasMany
    {
        return $this->hasMany(Device::class);
    }

    /** @return HasMany<RepairJob, $this> */
    public function repairJobs(): HasMany
    {
        return $this->hasMany(RepairJob::class);
    }
}
