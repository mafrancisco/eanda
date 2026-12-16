<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A physical count of one branch's stock. Written by StockCountService only.
 *
 * @property string $status
 * @property Carbon $created_at
 * @property Carbon|null $submitted_at
 * @property Carbon|null $posted_at
 */
class StockCount extends Model
{
    use BelongsToBranch, BelongsToOrganization;

    public const DRAFT = 'draft';

    public const COUNTING = 'counting';

    public const REVIEW = 'review';

    public const POSTED = 'posted';

    public const CANCELLED = 'cancelled';

    /** A branch runs one count at a time. */
    public const OPEN = [self::DRAFT, self::COUNTING, self::REVIEW];

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['submitted_at' => 'datetime', 'posted_at' => 'datetime'];
    }

    /** @return HasMany<StockCountItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(StockCountItem::class);
    }

    /** @return BelongsTo<User, $this> */
    public function starter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }

    /** @return BelongsTo<User, $this> */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /** @return BelongsTo<User, $this> */
    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }
}
