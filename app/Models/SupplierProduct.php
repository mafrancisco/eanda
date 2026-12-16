<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A product a supplier sells: their own SKU, the last price paid and how long they take. */
class SupplierProduct extends Model
{
    protected $fillable = ['supplier_id', 'product_id', 'supplier_sku', 'last_cost', 'lead_time_days'];

    protected function casts(): array
    {
        return ['last_cost' => 'decimal:2', 'lead_time_days' => 'integer'];
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }
}
