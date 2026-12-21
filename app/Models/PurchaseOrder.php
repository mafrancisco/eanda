<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * An order to a supplier for one branch. Written by PurchaseOrderService only.
 *
 * @property string $status
 * @property string $payment_status
 * @property string $subtotal
 * @property string $grand_total
 * @property string $amount_paid
 * @property array<string, mixed>|null $supplier_snapshot
 * @property Carbon $created_at
 * @property Carbon|null $ordered_at
 * @property Carbon|null $approved_at
 * @property Carbon|null $expected_at
 */
class PurchaseOrder extends Model
{
    use BelongsToBranch, BelongsToOrganization, SoftDeletes;

    public const DRAFT = 'draft';

    public const PENDING_APPROVAL = 'pending_approval';

    public const ORDERED = 'ordered';

    public const PARTIALLY_RECEIVED = 'partially_received';

    public const RECEIVED = 'received';

    public const CANCELLED = 'cancelled';

    /** Goods can still arrive against these. */
    public const RECEIVABLE = [self::ORDERED, self::PARTIALLY_RECEIVED];

    /** The supplier can be paid once the order is placed. */
    public const PAYABLE = [self::ORDERED, self::PARTIALLY_RECEIVED, self::RECEIVED];

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'ordered_at' => 'datetime', 'approved_at' => 'datetime', 'expected_at' => 'date',
            'subtotal' => 'decimal:2', 'tax_total' => 'decimal:2', 'grand_total' => 'decimal:2', 'amount_paid' => 'decimal:2',
            'supplier_snapshot' => 'array',
        ];
    }

    /** @return HasMany<PurchaseOrderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class);
    }

    /** @return HasMany<SupplierPayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(SupplierPayment::class);
    }

    /** @return HasMany<PurchaseReceipt, $this> */
    public function receipts(): HasMany
    {
        return $this->hasMany(PurchaseReceipt::class);
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
