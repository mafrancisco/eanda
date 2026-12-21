<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One line of the append-only cash ledger. MySQL triggers reject UPDATE and DELETE. The model
 * refuses them too. A correction is a new line with a reason.
 *
 * @property string $type
 * @property string $direction
 * @property string $amount
 */
class CashMovement extends Model
{
    use BelongsToBranch, BelongsToOrganization;

    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Cash movements cannot be changed. Write a new movement instead.'));
        static::deleting(fn () => throw new LogicException('Cash movements cannot be deleted. Write a new movement instead.'));
    }

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    /** @return BelongsTo<CashDrawer, $this> */
    public function drawer(): BelongsTo
    {
        return $this->belongsTo(CashDrawer::class, 'cash_drawer_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
