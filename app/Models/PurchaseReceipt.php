<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Goods received into a branch. Receipts are immutable: a mistake is fixed with an adjustment.
 *
 * @property Carbon $received_at
 */
class PurchaseReceipt extends Model
{
    use BelongsToBranch, BelongsToOrganization;

    protected $fillable = ['branch_id', 'receipt_number', 'purchase_order_id', 'supplier_id', 'received_by', 'received_at', 'supplier_invoice_no', 'reason', 'notes'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('A receipt cannot be changed. Record an adjustment instead.'));
        static::deleting(fn () => throw new LogicException('A receipt cannot be deleted. Record an adjustment instead.'));
    }

    protected function casts(): array
    {
        return ['received_at' => 'datetime'];
    }

    /** @return HasMany<PurchaseReceiptItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(PurchaseReceiptItem::class);
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    /** @return BelongsTo<PurchaseOrder, $this> */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }
}
