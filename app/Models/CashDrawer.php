<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One cashier's till for one shift. Written by CashDrawerService only.
 *
 * @property string $status
 * @property string $opening_balance
 * @property string|null $expected_cash
 * @property string|null $counted_cash
 * @property string|null $variance
 * @property Carbon $business_date
 * @property Carbon $opened_at
 * @property Carbon|null $closed_at
 * @property Carbon|null $reconciled_at
 */
class CashDrawer extends Model
{
    use BelongsToBranch, BelongsToOrganization;

    public const OPEN = 'open';

    public const CLOSED = 'closed';

    public const RECONCILED = 'reconciled';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'business_date' => 'date', 'opened_at' => 'datetime', 'closed_at' => 'datetime', 'reconciled_at' => 'datetime',
            'opening_balance' => 'decimal:2', 'expected_cash' => 'decimal:2', 'counted_cash' => 'decimal:2', 'variance' => 'decimal:2',
        ];
    }

    /** @return HasMany<CashMovement, $this> */
    public function movements(): HasMany
    {
        return $this->hasMany(CashMovement::class);
    }

    /** @return BelongsTo<User, $this> */
    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    /** @return BelongsTo<User, $this> */
    public function reconciler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reconciled_by');
    }
}
