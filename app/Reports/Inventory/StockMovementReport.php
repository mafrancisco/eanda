<?php

namespace App\Reports\Inventory;

use App\Enums\MovementType;
use App\Models\User;
use App\Reports\Column;
use App\Reports\Report;
use App\Reports\ReportFilters;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Every line of the stock ledger in the range. Cost columns need products.view-cost. */
class StockMovementReport extends Report
{
    public function key(): string
    {
        return 'stock-movements';
    }

    public function title(): string
    {
        return 'Stock movement';
    }

    public function group(): string
    {
        return self::INVENTORY;
    }

    public function description(): string
    {
        return 'Every unit in and out of stock in the range, with the balance after each movement.';
    }

    public function filters(): array
    {
        return ['dates', 'branch', 'staff'];
    }

    public function columns(ReportFilters $f, User $user): array
    {
        $cost = $user->can('products.view-cost');

        return [
            Column::datetime('date', 'When'),
            Column::text('branch', 'Branch'),
            Column::text('product', 'Product'),
            Column::text('sku', 'SKU'),
            Column::text('type', 'Movement'),
            Column::int('quantity', 'Quantity', false),
            Column::int('balance', 'Balance after', false),
            ...($cost ? [Column::money('unit_cost', 'Unit cost', false), Column::money('value', 'Value', false)] : []),
            Column::text('notes', 'Reference'),
            Column::text('by', 'By'),
        ];
    }

    public function source(ReportFilters $f, User $user): Builder
    {
        return $f->scope(DB::table('inventory_movements as m'), 'm', 'created_at')
            ->join('products as p', 'p.id', '=', 'm.product_id')->join('branches as b', 'b.id', '=', 'm.branch_id')->join('users as u', 'u.id', '=', 'm.created_by')
            ->when($f->staffId, fn (Builder $q, int $id) => $q->where('m.created_by', $id))
            ->orderBy('m.created_at')->orderBy('m.id')
            ->selectRaw('m.created_at AS date, b.name AS branch, p.name AS product, p.sku AS sku, m.movement_type AS type, m.quantity AS quantity,
                m.balance_after AS balance, m.unit_cost AS unit_cost, m.total_cost AS value, m.notes AS notes, u.name AS `by`');
    }

    public function present(array $row): array
    {
        $row['type'] = MovementType::tryFrom((string) $row['type'])?->label() ?? $row['type'];

        return $row;
    }
}
