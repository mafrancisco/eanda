<?php

namespace App\Services;

use App\Models\Product;

class ProductService
{
    /** Next free SKU in the SKU-000001 series. Uniqueness is still enforced by the database. */
    public function suggestSku(): string
    {
        $last = Product::withTrashed()->where('sku', 'regexp', '^SKU-[0-9]+$')
            ->selectRaw('MAX(CAST(SUBSTRING(sku, 5) AS UNSIGNED)) as max_number')
            ->value('max_number');

        return 'SKU-'.str_pad((string) ((int) $last + 1), 6, '0', STR_PAD_LEFT);
    }
}
