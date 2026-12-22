<?php

namespace App\Reports\Inventory;

use App\Enums\MovementType;
use App\Models\TransactionItem;
use App\Models\User;
use App\Reports\Column;
use App\Reports\Report;
use App\Reports\ReportFilters;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * How fast each product leaves the shelf. Units out count sales and parts used in repairs, less what
 * came back. The busiest fifth of the products that moved are fast and the quietest fifth are slow.
 * A product with stock that did not move at all is "not moving", the one most worth looking at.
 */
class FastSlowMovingReport extends Report
{
    /** The share of moving products marked fast, and the share marked slow. */
    private const BAND = 0.2;

    public function key(): string
    {
        return 'fast-slow-moving';
    }

    public function title(): string
    {
        return 'Fast and slow moving';
    }

    public function group(): string
    {
        return self::INVENTORY;
    }

    public function description(): string
    {
        return 'Units sold or used in repairs per product over the range, how long the stock on hand would last, and which items are not moving at all.';
    }

    public function filters(): array
    {
        return ['dates', 'branch'];
    }

    public function defaultFrom(CarbonImmutable $today): CarbonImmutable
    {
        return $today->subDays(29);
    }

    public function columns(ReportFilters $f, User $user): array
    {
        return [
            Column::int('rank', 'Rank', false),
            Column::text('product', 'Product'),
            Column::text('sku', 'SKU'),
            Column::int('units', 'Units out'),
            Column::decimal('per_day', 'Per day'),
            Column::int('on_hand', 'On hand now'),
            Column::decimal('days_cover', 'Days of stock'),
            Column::text('class', 'Class'),
        ];
    }

    public function source(ReportFilters $f, User $user): array
    {
        $out = [MovementType::Sale->value, MovementType::RepairConsumption->value];
        $back = MovementType::RepairReversal->value;
        $returned = MovementType::ReturnIn->value;
        $item = (new TransactionItem)->getMorphClass();

        $moved = $f->scope(DB::table('inventory_movements as m'), 'm', 'created_at')
            ->where(fn ($q) => $q->whereIn('m.movement_type', $out)->orWhere('m.movement_type', $back)
                ->orWhere(fn ($q) => $q->where('m.movement_type', $returned)->where('m.reference_type', $item)))
            ->groupBy('m.product_id')->selectRaw('m.product_id, -SUM(m.quantity) AS units');

        $rows = DB::table('products as p')
            ->joinSub(DB::table('inventory_stocks')->where('organization_id', $f->organizationId)->whereIn('branch_id', $f->branchIds)
                ->groupBy('product_id')->selectRaw('product_id, SUM(quantity_on_hand) AS on_hand'), 's', 's.product_id', '=', 'p.id')
            ->leftJoinSub($moved, 'mv', 'mv.product_id', '=', 'p.id')
            ->where('p.organization_id', $f->organizationId)->where('p.is_active', true)->whereNull('p.deleted_at')
            ->where(fn ($q) => $q->where('s.on_hand', '>', 0)->orWhere('mv.units', '>', 0))
            ->orderByDesc(DB::raw('COALESCE(mv.units, 0)'))->orderBy('p.name')
            ->get(['p.name', 'p.sku', DB::raw('GREATEST(COALESCE(mv.units, 0), 0) AS units'), 's.on_hand'])->all();

        $days = max(1, $f->days());
        $moving = count(array_filter($rows, fn ($r) => (int) $r->units > 0));
        $band = max(1, (int) floor($moving * self::BAND));

        $result = [];
        foreach (array_values($rows) as $i => $r) {
            $units = (int) $r->units;
            $perDay = $units / $days;
            $result[] = [
                'rank' => $i + 1,
                'product' => $r->name,
                'sku' => $r->sku,
                'units' => $units,
                'per_day' => (string) round($perDay, 2),
                'on_hand' => (int) $r->on_hand,
                'days_cover' => $perDay > 0 ? (string) round(max(0, (int) $r->on_hand) / $perDay, 1) : null,
                'class' => match (true) {
                    $units === 0 => 'Not moving',
                    $i < $band => 'Fast',
                    $i >= $moving - $band => 'Slow',
                    default => 'Normal',
                },
            ];
        }

        return $result;
    }
}
