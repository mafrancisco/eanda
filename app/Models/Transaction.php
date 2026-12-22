<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToOrganization;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * A sale, or the bill of one repair. Written by TransactionService and RepairBilling only.
 * Completed transactions are never edited. A correction is a void or a refund.
 *
 * @property string $transaction_number
 * @property string $type
 * @property string $status
 * @property string $subtotal
 * @property string $discount_total
 * @property string $tax_total
 * @property string $grand_total
 * @property string $amount_paid
 * @property string $refunded_total
 * @property string $returned_total
 * @property string $balance
 * @property string $total_cost
 * @property int $reprint_count
 * @property Carbon $transacted_at
 * @property array<string, mixed>|null $customer_snapshot
 * @property array<string, mixed>|null $branch_snapshot
 * @property array<string, mixed>|null $business_snapshot
 */
class Transaction extends Model
{
    use BelongsToBranch, BelongsToOrganization;

    public const OPEN = 'open';

    public const COMPLETED = 'completed';

    public const VOIDED = 'voided';

    public const TYPES = ['repair', 'parts_sale', 'accessories_sale', 'service', 'package', 'misc'];

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'transacted_at' => 'datetime',
            'subtotal' => 'decimal:2', 'discount_total' => 'decimal:2', 'tax_total' => 'decimal:2', 'grand_total' => 'decimal:2',
            'amount_paid' => 'decimal:2', 'refunded_total' => 'decimal:2', 'returned_total' => 'decimal:2', 'balance' => 'decimal:2', 'total_cost' => 'decimal:2',
            'customer_snapshot' => 'array', 'branch_snapshot' => 'array', 'business_snapshot' => 'array',
        ];
    }

    /**
     * What the customer still owes: the total, less goods they gave back, less the money kept
     * (paid minus refunded). Never below zero.
     */
    public function owing(): Money
    {
        $owed = Money::of((string) $this->grand_total)->sub((string) $this->returned_total);
        $kept = Money::of((string) $this->amount_paid)->sub((string) $this->refunded_total);
        $left = $owed->sub($kept);

        return $left->isPositive() ? $left : Money::zero();
    }

    /** Money held beyond what is owed, which can be handed back. */
    public function overpaid(): Money
    {
        $owed = Money::of((string) $this->grand_total)->sub((string) $this->returned_total);
        $owed = $owed->isPositive() ? $owed : Money::zero();
        $kept = Money::of((string) $this->amount_paid)->sub((string) $this->refunded_total);
        $extra = $kept->sub($owed);

        return $extra->isPositive() ? $extra : Money::zero();
    }

    /** @return HasMany<TransactionItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(TransactionItem::class);
    }

    /** @return HasMany<Payment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /** @return HasMany<Refund, $this> */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }

    /** @return HasOne<TransactionVoid, $this> */
    public function void(): HasOne
    {
        return $this->hasOne(TransactionVoid::class);
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    /** @return BelongsTo<RepairJob, $this> */
    public function repairJob(): BelongsTo
    {
        return $this->belongsTo(RepairJob::class);
    }
}
