<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Money received against a transaction. The amount never changes. A void marks it reversed
 * and writes a refund row beside it.
 *
 * @property string $payment_number
 * @property string $amount
 * @property string|null $tendered
 * @property string|null $change_given
 * @property string|null $reference_no
 * @property string $kind
 * @property string $status
 * @property Carbon $paid_at
 */
class Payment extends Model
{
    use BelongsToBranch, BelongsToOrganization;

    public const POSTED = 'posted';

    public const REVERSED = 'reversed';

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        static::updating(function (self $payment): void {
            // Only the status may move, and only from posted to reversed.
            $changed = array_keys($payment->getDirty());
            if (array_diff($changed, ['status', 'updated_at']) !== [] || $payment->getOriginal('status') !== self::POSTED) {
                throw new LogicException('A payment cannot be changed.');
            }
        });
        static::deleting(fn () => throw new LogicException('A payment cannot be deleted.'));
    }

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'tendered' => 'decimal:2', 'change_given' => 'decimal:2', 'paid_at' => 'datetime'];
    }

    /** @return BelongsTo<Transaction, $this> */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    /** @return BelongsTo<PaymentMethod, $this> */
    public function method(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class, 'payment_method_id');
    }

    /** @return BelongsTo<User, $this> */
    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }
}
