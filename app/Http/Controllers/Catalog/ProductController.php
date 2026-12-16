<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Http\Requests\Catalog\ProductRequest;
use App\Models\DeviceModel;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Supplier;
use App\Services\ProductService;
use App\Support\ImageUpload;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

/** Routes are protected by the products.* permission middleware. */
class ProductController extends Controller
{
    public function __construct(private readonly ProductService $products) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'integer'],
            'status' => ['nullable', 'in:active,inactive'],
        ]);
        $user = $request->user();
        $showCost = $user->can('products.view-cost');

        $rows = Product::query()
            ->with('category:id,name')
            ->when($filters['search'] ?? null, fn ($q, $s) => $q->where(fn ($q) => $q
                ->where('name', 'like', "%{$s}%")->orWhere('sku', 'like', "%{$s}%")->orWhere('barcode', 'like', "%{$s}%")->orWhere('brand', 'like', "%{$s}%")))
            ->when($filters['category'] ?? null, fn ($q, $c) => $q->where('category_id', $c))
            ->when(($filters['status'] ?? null) === 'active', fn ($q) => $q->where('is_active', true))
            ->when(($filters['status'] ?? null) === 'inactive', fn ($q) => $q->where('is_active', false))
            ->orderBy('name')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (Product $p) => [
                'id' => $p->id,
                'sku' => $p->sku,
                'barcode' => $p->barcode,
                'name' => $p->name,
                'brand' => $p->brand,
                'category' => $p->category->name,
                'selling_price' => $p->selling_price,
                'cost_price' => $showCost ? $p->cost_price : null,
                'is_active' => $p->is_active,
                'image_url' => $p->image_path ? Storage::disk('public')->url($p->image_path) : null,
            ]);

        return Inertia::render('catalog/products/Index', [
            'products' => $rows,
            'filters' => $filters,
            'categories' => $this->categoryOptions(),
            'can' => ['manage' => $user->can('products.manage'), 'viewCost' => $showCost],
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('catalog/products/Form', [
            'product' => null,
            'suggestedSku' => $this->products->suggestSku(),
            ...$this->formOptions(),
        ]);
    }

    public function store(ProductRequest $request): RedirectResponse
    {
        DB::transaction(function () use ($request): void {
            $product = new Product($this->attributes($request, null));
            $product->save();
            $product->compatibleModels()->sync($request->input('compatible_model_ids', []));
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Product created.')]);

        return to_route('catalog.products.index');
    }

    public function edit(Request $request, Product $product): Response
    {
        $showCost = $request->user()->can('products.view-cost');

        return Inertia::render('catalog/products/Form', [
            'product' => [
                ...$product->only(['id', 'sku', 'barcode', 'name', 'category_id', 'brand', 'supplier_id', 'description', 'selling_price', 'reorder_level', 'unit', 'is_serialized', 'is_service_part', 'is_active']),
                'cost_price' => $showCost ? $product->cost_price : null,
                'image_url' => $product->image_path ? Storage::disk('public')->url($product->image_path) : null,
                'compatible_model_ids' => $product->compatibleModels()->pluck('device_models.id')->all(),
            ],
            'suggestedSku' => null,
            ...$this->formOptions(),
        ]);
    }

    public function update(ProductRequest $request, Product $product): RedirectResponse
    {
        DB::transaction(function () use ($request, $product): void {
            $old = $product->image_path;
            $product->update($this->attributes($request, $product));
            $product->compatibleModels()->sync($request->input('compatible_model_ids', []));

            if ($old && $old !== $product->image_path) {
                Storage::disk('public')->delete($old);
            }
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Product saved.')]);

        return to_route('catalog.products.index');
    }

    /** Products are deactivated, never deleted, so old records keep their reference. */
    public function status(Request $request, Product $product): RedirectResponse
    {
        $product->update(['is_active' => $request->boolean('is_active')]);

        Inertia::flash('toast', ['type' => 'success', 'message' => $product->is_active ? __('Product activated.') : __('Product deactivated.')]);

        return back();
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(ProductRequest $request, ?Product $product): array
    {
        $data = $request->safe()->except(['compatible_model_ids', 'image', 'remove_image']);

        // People who cannot see suppliers never send one, so keep what is stored.
        if (! $request->user()->can('suppliers.view')) {
            unset($data['supplier_id']);
        }

        // Cost price changes need their own permission. Others keep the stored value.
        if (! $request->user()->can('products.set-cost')) {
            unset($data['cost_price']);
        } else {
            $data['cost_price'] ??= '0';
        }

        if ($request->hasFile('image')) {
            $data['image_path'] = ImageUpload::store($request->file('image'), 'public', 'products', 800);
        } elseif ($request->boolean('remove_image')) {
            $data['image_path'] = null;
        }

        return $data;
    }

    /** @return array<int, array{value: int, label: string}> */
    private function categoryOptions(): array
    {
        return ProductCategory::query()->orderBy('name')->get(['id', 'name', 'is_active'])
            ->map(fn (ProductCategory $c) => ['value' => $c->id, 'label' => $c->name.($c->is_active ? '' : ' (inactive)')])->all();
    }

    /** @return array<string, mixed> */
    private function formOptions(): array
    {
        return [
            'categories' => $this->categoryOptions(),
            'models' => DeviceModel::query()->with('brand:id,name')->orderBy('name')->get()
                ->map(fn (DeviceModel $m) => ['id' => $m->id, 'label' => "{$m->brand->name} {$m->name}"])
                ->sortBy('label')->values()->all(),
            'canSetCost' => auth()->user()->can('products.set-cost'),
            // Only people who may see suppliers can choose one.
            'suppliers' => auth()->user()->can('suppliers.view')
                ? Supplier::query()->orderBy('name')->get(['id', 'name', 'is_active'])->map(fn (Supplier $s) => ['value' => $s->id, 'label' => $s->name.($s->is_active ? '' : ' (inactive)')])->all()
                : [],
        ];
    }
}
