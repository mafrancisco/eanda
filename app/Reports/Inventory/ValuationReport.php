<?php

namespace App\Reports\Inventory;

use App\Models\User;
use App\Reports\Column;
use App\Reports\Report;
use App\Reports\ReportFilters;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What the stock is worth today at moving average cost, per product across the chosen branches.
 * Negative stock is left out of the value, the same as the dashboard.
 */
class ValuationReport extends Report
{
    public function key(): string
    {
        return 'valuation';
    }

    public function title(): string
    {
        return 'Inventory valuation';
    }

    public function group(): string
    {
        return self::INVENTORY;
    }

    public function description(): string
    {
        return 'Units on hand and their value at moving average cost, per product.';
    }

    public function extraPermission(): ?string
    {
        return 'products.view-cost';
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
            Column::int('units', 'Units on hand'),
            Column::money('avg_cost', 'Average cost', false),
            Column::money('value', 'Value'),
        ];
    }

    public function source(ReportFilters $f, User $user): Builder
    {
        return DB::table('inventory_stocks as s')
            ->join('products as p', 'p.id', '=', 's.product_id')->join('product_categories as c', 'c.id', '=', 'p.category_id')
            ->where('s.organization_id', $f->organizationId)->whereIn('s.branch_id', $f->branchIds)->where('s.quantity_on_hand', '>', 0)
            ->groupBy('p.id', 'p.name', 'p.sku', 'c.name')->orderByDesc(DB::raw('SUM(s.quantity_on_hand * s.average_cost)'))
            ->selectRaw('p.name AS product, p.sku AS sku, c.name AS category, SUM(s.quantity_on_hand) AS units,
                SUM(s.quantity_on_hand * s.average_cost) / SUM(s.quantity_on_hand) AS avg_cost, SUM(s.quantity_on_hand * s.average_cost) AS value');
    }
}
