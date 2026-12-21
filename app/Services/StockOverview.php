<?php

namespace App\Services;

use App\Models\Product;
use App\Models\User;
use App\Support\MovingAverage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Read-only stock queries for the overview and valuation screens. For a user working in one
 * branch the figures are that branch's. For an all-branch user working in "All branches" they
 * are consolidated across the organization.
 */
class StockOverview
{
    public function __construct(private readonly BranchContext $context) {}

    /** The branch the figures are for, or null for the consolidated view. */
    public function branchId(User $user): ?int
    {
        $branchId = $this->context->currentId($user);

        // A null branch means "all branches", which only all-branch users can have.
        abort_if($branchId === null && ! $user->canAccessAllBranches(), 403);

        return $branchId;
    }

    /**
     * Products with their stock in the current scope: on_hand, reserved and stock_value columns.
     *
     * @param  array{search?: string|null, category?: int|string|null, status?: string|null}  $filters
     * @return Builder<Product>
     */
    public function products(User $user, array $filters): Builder
    {
        $branchId = $this->branchId($user);

        $stock = $branchId !== null
            ? DB::table('inventory_stocks')->where('branch_id', $branchId)
                ->selectRaw('product_id, quantity_on_hand AS on_hand, quantity_reserved AS reserved, quantity_on_hand * average_cost AS stock_value')
            : DB::table('inventory_stocks')->where('organization_id', $user->organization_id)->groupBy('product_id')
                ->selectRaw('product_id, SUM(quantity_on_hand) AS on_hand, SUM(quantity_reserved) AS reserved, SUM(quantity_on_hand * average_cost) AS stock_value');

        $onHand = 'COALESCE(s.on_hand, 0)';

        return Product::query()
            ->leftJoinSub($stock, 's', 's.product_id', '=', 'products.id')
            ->select('products.*')
            ->selectRaw("{$onHand} AS on_hand, COALESCE(s.reserved, 0) AS reserved, COALESCE(s.stock_value, 0) AS stock_value")
            // Inactive products only show while they still hold stock.
            ->where(fn (Builder $q) => $q->where('products.is_active', true)->orWhereRaw("{$onHand} <> 0"))
            ->when($filters['search'] ?? null, fn (Builder $q, string $s) => $q->where(fn (Builder $q) => $q
                ->where('products.name', 'like', "%{$s}%")->orWhere('products.sku', 'like', "%{$s}%")
                ->orWhere('products.barcode', 'like', "%{$s}%")->orWhere('products.brand', 'like', "%{$s}%")))
            ->when($filters['category'] ?? null, fn (Builder $q, $c) => $q->where('products.category_id', $c))
            ->when(($filters['status'] ?? null) === 'out', fn (Builder $q) => $q->whereRaw("{$onHand} <= 0"))
            ->when(($filters['status'] ?? null) === 'low', fn (Builder $q) => $q->whereRaw("{$onHand} > 0 AND {$onHand} <= products.reorder_level"))
            // Exactly what the low-stock alert watches: a reorder level is set and the stock has reached it.
            ->when(($filters['status'] ?? null) === 'reorder', fn (Builder $q) => $q->whereRaw("products.reorder_level > 0 AND {$onHand} <= products.reorder_level"))
            ->when(($filters['status'] ?? null) === 'in', fn (Builder $q) => $q->whereRaw("{$onHand} > products.reorder_level"));
    }

    /**
     * Totals for everything the filters match, not just the current page.
     *
     * @param  Builder<Product>  $products
     * @return array{products: int, units: int, value: string, low: int, out: int}
     */
    public function summary(Builder $products): array
    {
        $row = DB::query()->fromSub($products->toBase(), 't')->selectRaw(
            'COUNT(*) AS products, COALESCE(SUM(on_hand), 0) AS units, COALESCE(SUM(stock_value), 0) AS value, '
            .'COALESCE(SUM(on_hand <= 0), 0) AS out_count, COALESCE(SUM(on_hand > 0 AND on_hand <= reorder_level), 0) AS low_count'
        )->first();

        return [
            'products' => (int) $row->products,
            'units' => (int) $row->units,
            'value' => bcadd(MovingAverage::num((string) $row->value), '0', 2),
            'low' => (int) $row->low_count,
            'out' => (int) $row->out_count,
        ];
    }

    /** 'out', 'low' or 'in' for a product's stock level. */
    public static function state(int $onHand, int $reorderLevel): string
    {
        return $onHand <= 0 ? 'out' : ($onHand <= $reorderLevel ? 'low' : 'in');
    }
}
