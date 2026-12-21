<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\InventoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Product lookup for the stock forms. Route needs inventory.view. */
class ProductSearchController extends Controller
{
    public function __invoke(Request $request, InventoryService $inventory): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'q' => ['required', 'string', 'min:2', 'max:100'],
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->where('organization_id', $user->organization_id)],
        ]);
        $branch = isset($data['branch_id']) ? $user->branches()->whereKey($data['branch_id'])->first() ?? abort(404) : null;
        $term = trim($data['q']);
        $cost = $user->can('products.view-cost');
        $detail = $user->can('inventory.history');

        $products = Product::query()->where('is_active', true)
            ->where(fn ($q) => $q->where('name', 'like', "%{$term}%")->orWhere('sku', 'like', "%{$term}%")->orWhere('barcode', $term))
            ->orderBy('name')->limit(10)->get();

        return response()->json(['products' => $products->map(fn (Product $p) => [
            'id' => $p->id,
            'sku' => $p->sku,
            'name' => $p->name,
            'unit' => $p->unit,
            'on_hand' => $branch && $detail ? $inventory->onHand($branch, $p) : null,
            'avg_cost' => $branch && $cost ? $inventory->averageCost($branch, $p) : null,
            'cost_price' => $cost ? $p->cost_price : null,
            'selling_price' => $p->selling_price,
        ])->values()]);
    }
}
