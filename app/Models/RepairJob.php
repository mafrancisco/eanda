<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToOrganization;
use Database\Factories\RepairJobFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $organization_id
 * @property int $branch_id
 * @property string $tracking_number
 * @property string $status_code
 * @property Carbon $received_at
 * @property string $estimated_cost
 * @property string|null $approved_estimate
 * @property int $customer_id
 * @property int $device_id
 * @property int $received_by
 * @property int|null $technician_id
 * @property string $priority
 * @property array<string, mixed>|null $business_snapshot
 * @property array<string, mixed>|null $customer_snapshot
 * @property array<string, mixed>|null $branch_snapshot
 * @property int $warranty_days
 * @property string|null $device_passcode
 * @property numeric-string $balance
 * @property string $down_payment
 * @property Carbon|null $estimated_completion_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $released_at
 */
class RepairJob extends Model
{
    /** @use HasFactory<RepairJobFactory> */
    use Auditable, BelongsToBranch, BelongsToOrganization, HasFactory, SoftDeletes;

    protected $fillable = ['branch_id', 'tracking_number', 'customer_id', 'device_id', 'transaction_id', 'original_repair_job_id', 'received_by', 'technician_id', 'status_code', 'received_at', 'estimated_completion_at', 'completed_at', 'released_at', 'reported_problem', 'device_condition', 'physical_damage', 'accessories_received', 'device_passcode', 'initial_diagnosis', 'estimated_cost', 'approved_estimate', 'down_payment', 'balance', 'warranty_days', 'priority', 'customer_snapshot', 'branch_snapshot', 'business_snapshot'];

    protected $hidden = ['device_passcode'];

    protected function casts(): array
    {
        return ['received_at' => 'datetime', 'estimated_completion_at' => 'datetime', 'completed_at' => 'datetime', 'released_at' => 'datetime', 'device_passcode' => 'encrypted', 'estimated_cost' => 'decimal:2', 'approved_estimate' => 'decimal:2', 'down_payment' => 'decimal:2', 'balance' => 'decimal:2', 'customer_snapshot' => 'array', 'branch_snapshot' => 'array', 'business_snapshot' => 'array'];
    }

    /**
     * Jobs the user may see: every job in their branches, or only their own assignments.
     *
     * @param  Builder<RepairJob>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if (! $user->can('repairs.view-all')) {
            $query->where($query->qualifyColumn('technician_id'), $user->id);
        }
    }

    /** The customer approved an estimate, and the estimate has changed since. */
    public function needsReapproval(): bool
    {
        if ($this->approved_estimate === null) {
            return false;
        }
        /** @var numeric-string $current */
        $current = (string) $this->estimated_cost;

        /** @var numeric-string $approved */
        $approved = $this->approved_estimate;

        return bccomp($approved, $current, 2) !== 0;
    }

    /** @return BelongsTo<RepairJob, $this> */
    public function originalJob(): BelongsTo
    {
        return $this->belongsTo(self::class, 'original_repair_job_id');
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<Device, $this> */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    /** @return BelongsTo<User, $this> */
    public function technician(): BelongsTo
    {
        return $this->belongsTo(User::class, 'technician_id');
    }

    /** @return BelongsTo<User, $this> */
    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /** @return HasMany<RepairStatusHistory, $this> */
    public function statusHistories(): HasMany
    {
        return $this->hasMany(RepairStatusHistory::class);
    }

    /** @return HasMany<RepairDiagnosis, $this> */
    public function diagnoses(): HasMany
    {
        return $this->hasMany(RepairDiagnosis::class);
    }

    /** @return BelongsTo<Transaction, $this> */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    /** @return HasMany<RepairPart, $this> */
    public function parts(): HasMany
    {
        return $this->hasMany(RepairPart::class);
    }

    /** @return HasMany<RepairLabor, $this> */
    public function labor(): HasMany
    {
        return $this->hasMany(RepairLabor::class);
    }

    /** @return HasMany<RepairPhoto, $this> */
    public function photos(): HasMany
    {
        return $this->hasMany(RepairPhoto::class);
    }

    /** @return HasMany<RepairWarranty, $this> */
    public function warranties(): HasMany
    {
        return $this->hasMany(RepairWarranty::class);
    }
}
