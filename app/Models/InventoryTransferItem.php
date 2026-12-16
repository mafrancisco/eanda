<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryTransferItem extends Model
{
    public $timestamps = false;

    protected $guarded = ['*'];

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /** Units sent that never arrived. */
    public function shortfall(): int
    {
        return max(0, $this->quantity_released - $this->quantity_received);
    }
}
