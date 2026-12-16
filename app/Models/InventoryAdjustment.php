<?php

namespace App\Models;

use App\Enums\AdjustmentReason;
use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A stock change with a reason. Written by StockAdjustmentService only.
 *
 * @property AdjustmentReason $reason
 * @property string $status
 * @property Carbon $created_at
 * @property Carbon|null $approved_at
 */
class InventoryAdjustment extends Model
{
    use BelongsToBranch, BelongsToOrganization;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['reason' => AdjustmentReason::class, 'approved_at' => 'datetime'];
    }

    /** @return HasMany<InventoryAdjustmentItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(InventoryAdjustmentItem::class, 'adjustment_id');
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
