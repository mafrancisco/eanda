<?php

namespace App\Reports\Inventory;

use App\Models\User;
use App\Reports\Column;
use App\Reports\Report;
use App\Reports\ReportFilters;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Stock as it stands today, one row per product and branch: everything, only what is running low,
 * or only what is out. Low is the rule the low-stock alert uses (a reorder level is set and stock
 * is at or below it, but not out). Products never stocked in a branch have no row there.
 */
class StockReport extends Report
{
    public const CURRENT = 'current';

    public const LOW = 'low';

    public const OUT = 'out';

    public function __construct(private readonly string $kind) {}

    public function key(): string
    {
        return match ($this->kind) {
            self::CURRENT => 'current-inventory',
            self::LOW => 'low-stock',
            default => 'out-of-stock',
        };
    }

    public function title(): string
    {
        return match ($this->kind) {
            self::CURRENT => 'Current inventory',
            self::LOW => 'Low stock',
            default => 'Out of stock',
        };
    }

    public function group(): string
    {
        return self::INVENTORY;
    }

    public function description(): string
    {
        return match ($this->kind) {
            self::CURRENT => 'Every product in every branch, with what is on hand, reserved and available today.',
            self::LOW => 'Products at or below their reorder level, including any that have run out. The same rule as the low-stock alert.',
            default => 'Products with nothing left on the shelf.',
        };
    }

    public function filters(): array
    {
        return ['branch'];
    }

    public function columns(ReportFilters $f, User $user): array
    {
        return [
            Column::text('product', 'Product'),
            Column::text('sku', 'SKU'),
            Column::text('category', 'Category'),
            Column::text('branch', 'Branch'),
            Column::int('on_hand', 'On hand', $this->kind === self::CURRENT),
            ...($this->kind === self::CURRENT ? [Column::int('reserved', 'Reserved'), Column::int('available', 'Available')] : []),
            Column::int('reorder_level', 'Reorder level', false),
            ...($this->kind === self::LOW ? [Column::int('shortfall', 'Short by'), Column::text('state', 'Level')] : []),
            ...($this->kind === self::CURRENT ? [Column::text('state', 'Level')] : []),
            ...($this->kind !== self::CURRENT ? [Column::text('supplier', 'Usual supplier'), Column::datetime('last_movement', 'Last movement')] : []),
        ];
    }

    public function source(ReportFilters $f, User $user): Builder
    {
        $q = DB::table('inventory_stocks as s')
            ->join('products as p', 'p.id', '=', 's.product_id')->join('product_categories as c', 'c.id', '=', 'p.category_id')
            ->join('branches as b', 'b.id', '=', 's.branch_id')->leftJoin('suppliers as sup', 'sup.id', '=', 'p.supplier_id')
            ->where('s.organization_id', $f->organizationId)->whereIn('s.branch_id', $f->branchIds)
            ->where('p.is_active', true)->whereNull('p.deleted_at');

        match ($this->kind) {
            // The dashboard card and the alert count the same rows (Metrics::lowStockQuery).
            self::LOW => $q->where('p.reorder_level', '>', 0)->whereColumn('s.quantity_on_hand', '<=', 'p.reorder_level'),
            self::OUT => $q->where('s.quantity_on_hand', '<=', 0),
            default => null,
        };

        return $q->orderBy('p.name')->orderBy('b.name')->selectRaw("p.name AS product, p.sku AS sku, c.name AS category, b.name AS branch,
            s.quantity_on_hand AS on_hand, s.quantity_reserved AS reserved, s.quantity_on_hand - CAST(s.quantity_reserved AS SIGNED) AS available,
            p.reorder_level AS reorder_level, GREATEST(CAST(p.reorder_level AS SIGNED) - s.quantity_on_hand, 0) AS shortfall,
            CASE WHEN s.quantity_on_hand <= 0 THEN 'Out' WHEN p.reorder_level > 0 AND s.quantity_on_hand <= p.reorder_level THEN 'Low' ELSE 'In stock' END AS state,
            sup.name AS supplier, s.last_movement_at AS last_movement");
    }
}
