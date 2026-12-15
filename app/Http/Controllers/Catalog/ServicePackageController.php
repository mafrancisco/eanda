<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Http\Requests\Catalog\ServicePackageRequest;
use App\Models\Product;
use App\Models\Service;
use App\Models\ServicePackage;
use App\Models\ServicePackageItem;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Routes are protected by the services.* permission middleware. */
class ServicePackageController extends Controller
{
    public function index(Request $request): Response
    {
        $rows = ServicePackage::query()->with('items')->orderBy('name')->paginate(15)->withQueryString()
            ->through(fn (ServicePackage $p) => [
                'id' => $p->id,
                'code' => $p->code,
                'name' => $p->name,
                'price' => $p->price,
                'items_count' => $p->items->count(),
                'is_active' => $p->is_active,
            ]);

        return Inertia::render('catalog/packages/Index', [
            'packages' => $rows,
            'can' => ['manage' => $request->user()->can('services.manage')],
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('catalog/packages/Form', ['package' => null, ...$this->options()]);
    }

    public function store(ServicePackageRequest $request): RedirectResponse
    {
        DB::transaction(function () use ($request): void {
            $package = ServicePackage::create($request->safe()->only(['code', 'name', 'price', 'is_active']));
            $this->syncItems($package, $request->validated('items'));
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Package created.')]);

        return to_route('catalog.packages.index');
    }

    public function edit(ServicePackage $package): Response
    {
        return Inertia::render('catalog/packages/Form', [
            'package' => [
                ...$package->only(['id', 'code', 'name', 'price', 'is_active']),
                'items' => $package->items->map(fn (ServicePackageItem $i) => [
                    'type' => $i->service_id ? 'service' : 'product',
                    'id' => $i->service_id ?? $i->product_id,
                    'quantity' => $i->quantity,
                ])->values(),
            ],
            ...$this->options(),
        ]);
    }

    public function update(ServicePackageRequest $request, ServicePackage $package): RedirectResponse
    {
        DB::transaction(function () use ($request, $package): void {
            $package->update($request->safe()->only(['code', 'name', 'price', 'is_active']));
            $this->syncItems($package, $request->validated('items'));
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Package saved.')]);

        return to_route('catalog.packages.index');
    }

    public function status(Request $request, ServicePackage $package): RedirectResponse
    {
        $package->update(['is_active' => $request->boolean('is_active')]);

        Inertia::flash('toast', ['type' => 'success', 'message' => $package->is_active ? __('Package activated.') : __('Package deactivated.')]);

        return back();
    }

    /** @param  list<array{type: string, id: int, quantity: int}>  $items */
    private function syncItems(ServicePackage $package, array $items): void
    {
        $package->items()->delete();
        $package->items()->createMany(array_map(fn (array $i) => [
            'service_id' => $i['type'] === 'service' ? $i['id'] : null,
            'product_id' => $i['type'] === 'product' ? $i['id'] : null,
            'quantity' => $i['quantity'],
        ], $items));
    }

    /** @return array<string, mixed> */
    private function options(): array
    {
        return [
            'services' => Service::query()->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name', 'standard_price'])
                ->map(fn (Service $s) => ['id' => $s->id, 'label' => "{$s->code} · {$s->name}", 'price' => $s->standard_price]),
            'products' => Product::query()->where('is_active', true)->orderBy('name')->get(['id', 'sku', 'name', 'selling_price'])
                ->map(fn (Product $p) => ['id' => $p->id, 'label' => "{$p->sku} · {$p->name}", 'price' => $p->selling_price]),
        ];
    }
}
