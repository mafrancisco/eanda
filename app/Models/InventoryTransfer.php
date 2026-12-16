<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * Stock moving between two branches. Written by StockTransferService only.
 *
 * Both the sending and the receiving branch may see it, so it has no single branch scope.
 * `scopeVisibleTo` and route binding limit it to users who work in either branch.
 *
 * @property string $status
 * @property bool $has_discrepancy
 * @property Carbon $requested_at
 * @property Carbon|null $approved_at
 * @property Carbon|null $released_at
 * @property Carbon|null $received_at
 * @property Carbon|null $discrepancy_resolved_at
 */
class InventoryTransfer extends Model
{
    use BelongsToOrganization;

    public const REQUESTED = 'requested';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const CANCELLED = 'cancelled';

    public const IN_TRANSIT = 'in_transit';

    public const RECEIVED = 'received';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'requested_at' => 'datetime', 'approved_at' => 'datetime', 'released_at' => 'datetime', 'received_at' => 'datetime',
            'discrepancy_resolved_at' => 'datetime', 'has_discrepancy' => 'boolean',
        ];
    }

    /**
     * @param  Builder<InventoryTransfer>  $query
     * @return Builder<InventoryTransfer>
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        $ids = $user->accessibleBranchIds();

        return $query->where(fn (Builder $q) => $q->whereIn('from_branch_id', $ids)->orWhereIn('to_branch_id', $ids));
    }

    /** A transfer outside the user's branches is "not found", like any other branch record. */
    public function resolveRouteBinding($value, $field = null): ?Model
    {
        $user = Auth::user();

        return $user instanceof User
            ? $this->newQuery()->visibleTo($user)->where($field ?? $this->getRouteKeyName(), $value)->first()
            : null;
    }

    public function isOpen(): bool
    {
        return in_array($this->status, [self::REQUESTED, self::APPROVED, self::IN_TRANSIT], true);
    }

    /** @return HasMany<InventoryTransferItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(InventoryTransferItem::class, 'transfer_id');
    }

    /** @return BelongsTo<Branch, $this> */
    public function fromBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'from_branch_id')->withoutGlobalScopes();
    }

    /** @return BelongsTo<Branch, $this> */
    public function toBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'to_branch_id')->withoutGlobalScopes();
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

    /** @return BelongsTo<User, $this> */
    public function releaser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by');
    }

    /** @return BelongsTo<User, $this> */
    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /** @return BelongsTo<User, $this> */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'discrepancy_resolved_by');
    }
}
