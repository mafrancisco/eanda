<?php

namespace App\Services;

use App\Models\Branch;
use Illuminate\Support\Facades\DB;

/**
 * Finds products that have fallen to or below their reorder level and tells the branch once.
 * A product with a reorder level of zero is not watched. After the alert, the stock row stays
 * marked until the quantity rises above the reorder level again, so the same shortage never
 * produces a second notification.
 */
class LowStockService
{
    /** How many product names an alert lists before it says "and N more". */
    private const LISTED = 5;

    public function __construct(private readonly StockNotifier $notifier) {}

    /** @return array{notified: int, cleared: int} stock rows alerted and stock rows that recovered */
    public function sweep(): array
    {
        $cleared = $this->clearRestocked();
        $notified = 0;

        $low = DB::table('inventory_stocks as s')->join('products as p', 'p.id', '=', 's.product_id')
            ->whereNull('s.low_stock_notified_at')->where('p.is_active', true)->whereNull('p.deleted_at')
            ->where('p.reorder_level', '>', 0)->whereColumn('s.quantity_on_hand', '<=', 'p.reorder_level')
            ->orderBy('s.branch_id')->orderBy('s.quantity_on_hand')->orderBy('p.name')
            ->get(['s.id', 's.branch_id', 'p.name', 's.quantity_on_hand as on_hand', 'p.reorder_level']);

        foreach ($low->groupBy('branch_id') as $branchId => $rows) {
            // Claim the rows first. A row another sweep already claimed is left out, so nobody is told twice.
            $ids = $rows->pluck('id')->all();
            DB::table('inventory_stocks')->whereIn('id', $ids)->whereNull('low_stock_notified_at')->update(['low_stock_notified_at' => now()]);

            $branch = Branch::query()->withoutGlobalScopes()->find($branchId);
            if ($branch === null) {
                continue;
            }

            $this->notifier->lowStock($branch, $rows->count(), array_values($rows->take(self::LISTED)->map(fn (object $r) => "{$r->name} ({$r->on_hand})")->all()));
            $notified += $rows->count();
        }

        return ['notified' => $notified, 'cleared' => $cleared];
    }

    /** Lets a product alert again once it is back above its reorder level, or no longer watched. */
    private function clearRestocked(): int
    {
        return DB::table('inventory_stocks as s')->join('products as p', 'p.id', '=', 's.product_id')
            ->whereNotNull('s.low_stock_notified_at')
            ->where(fn ($q) => $q->whereColumn('s.quantity_on_hand', '>', 'p.reorder_level')->orWhere('p.reorder_level', 0)->orWhere('p.is_active', false))
            ->update(['s.low_stock_notified_at' => null]);
    }
}
