<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\StockOverview;
use App\Support\MovingAverage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Stock levels per branch, or consolidated for all-branch users. Route needs inventory.view. */
class StockController extends Controller
{
    public function __construct(private readonly StockOverview $stocks) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'integer'],
            'status' => ['nullable', 'in:low,out,in,reorder'],
        ]);
        $user = $request->user();
        $detail = $user->can('inventory.history');
        $showCost = $user->can('products.view-cost');

        $query = $this->stocks->products($user, $filters);
        $summary = $this->stocks->summary($query);
        $branchId = $this->stocks->branchId($user);

        $page = $query->orderBy('products.name')->paginate(20)->withQueryString();

        // In the consolidated view, show where the stock sits.
        $breakdown = $branchId === null && $detail
            ? DB::table('inventory_stocks as s')->join('branches as b', 'b.id', '=', 's.branch_id')
                ->whereIn('s.product_id', $page->getCollection()->pluck('id'))->where('s.quantity_on_hand', '<>', 0)
                ->orderBy('b.code')->get(['s.product_id', 'b.code', 's.quantity_on_hand'])->groupBy('product_id')
            : collect();

        $categories = ProductCategory::query()->orderBy('name')->get(['id', 'name'])
            ->map(fn (ProductCategory $c) => ['value' => $c->id, 'label' => $c->name])->values();

        return Inertia::render('inventory/Stocks', [
            'products' => $page->through(function (Product $p) use ($detail, $showCost, $breakdown) {
                $onHand = (int) $p->getAttribute('on_hand');
                $reserved = (int) $p->getAttribute('reserved');
                $value = (string) $p->getAttribute('stock_value');

                return [
                    'id' => $p->id,
                    'sku' => $p->sku,
                    'name' => $p->name,
                    'unit' => $p->unit,
                    'reorder_level' => $p->reorder_level,
                    'available' => $onHand - $reserved,
                    'on_hand' => $detail ? $onHand : null,
                    'reserved' => $detail ? $reserved : null,
                    'avg_cost' => $showCost && $onHand > 0 ? MovingAverage::round(bcdiv(MovingAverage::num($value), MovingAverage::num($onHand), 8), MovingAverage::COST_SCALE) : null,
                    'value' => $showCost ? bcadd(MovingAverage::num($value), '0', 2) : null,
                    'state' => StockOverview::state($onHand, $p->reorder_level),
                    'breakdown' => $breakdown->get($p->id)?->map(fn ($r) => ['code' => $r->code, 'quantity' => (int) $r->quantity_on_hand])->values(),
                ];
            }),
            'summary' => [
                ...$summary,
                'value' => $showCost ? $summary['value'] : null,
            ],
            'filters' => $filters,
            'categories' => $categories,
            'scope' => $branchId === null
                ? ['consolidated' => true, 'branch' => null]
                : ['consolidated' => false, 'branch' => Branch::query()->whereKey($branchId)->value('name')],
            'can' => ['detail' => $detail, 'cost' => $showCost],
        ]);
    }
}
