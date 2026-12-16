<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Services\StockOverview;
use App\Support\MovingAverage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Stock value (quantity x average cost) by category and by branch. Route needs inventory.history and products.view-cost. */
class ValuationController extends Controller
{
    public function __construct(private readonly StockOverview $stocks) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $branchId = $this->stocks->branchId($user);

        $base = fn () => DB::table('inventory_stocks as s')
            ->where('s.organization_id', $user->organization_id)
            ->when($branchId !== null, fn ($q) => $q->where('s.branch_id', $branchId));

        $money = fn (mixed $v): string => bcadd(MovingAverage::num((string) $v), '0', 2);

        $byCategory = $base()
            ->join('products as p', 'p.id', '=', 's.product_id')->join('product_categories as c', 'c.id', '=', 'p.category_id')
            ->groupBy('c.id', 'c.name')->orderBy('c.name')
            ->selectRaw('c.name, COUNT(DISTINCT s.product_id) AS products, SUM(s.quantity_on_hand) AS units, SUM(s.quantity_on_hand * s.average_cost) AS value')
            ->get()->map(fn ($r) => ['name' => $r->name, 'products' => (int) $r->products, 'units' => (int) $r->units, 'value' => $money($r->value)])->values();

        $byBranch = $branchId === null
            ? $base()->join('branches as b', 'b.id', '=', 's.branch_id')->groupBy('b.id', 'b.code', 'b.name')->orderBy('b.name')
                ->selectRaw('b.code, b.name, COUNT(DISTINCT s.product_id) AS products, SUM(s.quantity_on_hand) AS units, SUM(s.quantity_on_hand * s.average_cost) AS value')
                ->get()->map(fn ($r) => ['name' => "{$r->name} ({$r->code})", 'products' => (int) $r->products, 'units' => (int) $r->units, 'value' => $money($r->value)])->values()
            : collect();

        $negative = (int) $base()->where('s.quantity_on_hand', '<', 0)->count();

        return Inertia::render('inventory/Valuation', [
            'byCategory' => $byCategory,
            'byBranch' => $byBranch,
            'total' => [
                'units' => (int) $byCategory->sum('units'),
                'value' => $money($byCategory->reduce(fn (string $carry, array $r) => bcadd(MovingAverage::num($carry), MovingAverage::num($r['value']), 2), '0')),
            ],
            'negativeStockRows' => $negative,
            'scope' => $branchId === null ? ['consolidated' => true, 'branch' => null] : ['consolidated' => false, 'branch' => Branch::query()->whereKey($branchId)->value('name')],
        ]);
    }
}
