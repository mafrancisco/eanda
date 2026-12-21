<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBranch;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a transaction, with the price, cost and tax as they were at the time of sale.
 *
 * @property string $item_type
 * @property string $description
 * @property int $quantity
 * @property string $unit_price
 * @property string|null $unit_cost
 * @property string $discount_amount
 * @property string $tax_rate
 * @property string $tax_amount
 * @property string $line_total
 * @property int|null $inventory_movement_id
 */
class TransactionItem extends Model
{
    use BelongsToBranch, BelongsToOrganization;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer', 'unit_price' => 'decimal:2', 'unit_cost' => 'decimal:4', 'discount_amount' => 'decimal:2',
            'tax_rate' => 'decimal:2', 'tax_amount' => 'decimal:2', 'line_total' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Transaction, $this> */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }
}
