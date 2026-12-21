<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Money paid to a supplier against a purchase order. Payments are never edited or deleted.
 *
 * @property string $amount
 * @property Carbon $paid_at
 */
class SupplierPayment extends Model
{
    use BelongsToBranch, BelongsToOrganization;

    /** Payment methods until the payment_methods table arrives with the POS (Phase 4b). */
    public const METHODS = ['cash' => 'Cash', 'bank_transfer' => 'Bank transfer', 'gcash' => 'GCash', 'maya' => 'Maya', 'check' => 'Check', 'other' => 'Other'];

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A supplier payment cannot be changed.'));
        static::deleting(fn () => throw new LogicException('A supplier payment cannot be deleted.'));
    }

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'paid_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }
}
