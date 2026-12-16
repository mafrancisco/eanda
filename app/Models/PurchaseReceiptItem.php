<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class PurchaseReceiptItem extends Model
{
    public $timestamps = false;

    protected $fillable = ['purchase_receipt_id', 'purchase_order_item_id', 'product_id', 'quantity', 'unit_cost'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Receipt lines cannot be changed.'));
        static::deleting(fn () => throw new LogicException('Receipt lines cannot be deleted.'));
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }
}
