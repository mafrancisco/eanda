<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cache of the movement ledger. Only InventoryService writes it, so there is no fillable list
 * and no factory. `inventory:reconcile` proves it still matches the ledger.
 */
class InventoryStock extends Model
{
    use BelongsToBranch, BelongsToOrganization;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['quantity_on_hand' => 'integer', 'quantity_reserved' => 'integer', 'last_movement_at' => 'datetime'];
    }

    /** Units a sale or job can still take. */
    public function available(): int
    {
        return $this->quantity_on_hand - $this->quantity_reserved;
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }
}
