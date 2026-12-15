<?php

namespace App\Http\Controllers\Catalog;

use App\Enums\RoleName;
use App\Http\Controllers\Controller;
use App\Http\Requests\Catalog\ServiceRequest;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Routes are protected by the services.* permission middleware. */
class ServiceController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'integer'],
            'status' => ['nullable', 'in:active,inactive'],
        ]);

        $rows = Service::query()
            ->with(['category:id,name'])
            ->when($filters['search'] ?? null, fn ($q, $s) => $q->where(fn ($q) => $q->where('name', 'like', "%{$s}%")->orWhere('code', 'like', "%{$s}%")))
            ->when($filters['category'] ?? null, fn ($q, $c) => $q->where('category_id', $c))
            ->when(($filters['status'] ?? null) === 'active', fn ($q) => $q->where('is_active', true))
            ->when(($filters['status'] ?? null) === 'inactive', fn ($q) => $q->where('is_active', false))
            ->orderBy('name')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (Service $s) => [
                'id' => $s->id,
                'code' => $s->code,
                'name' => $s->name,
                'category' => $s->category?->name,
                'standard_price' => $s->standard_price,
                'estimated_minutes' => $s->estimated_minutes,
                'warranty_days' => $s->warranty_days,
                'is_active' => $s->is_active,
            ]);

        return Inertia::render('catalog/services/Index', [
            'services' => $rows,
            'filters' => $filters,
            'categories' => $this->categoryOptions(),
            'can' => ['manage' => $request->user()->can('services.manage')],
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('catalog/services/Form', ['service' => null, ...$this->formOptions()]);
    }

    public function store(ServiceRequest $request): RedirectResponse
    {
        Service::create($request->validated());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Service created.')]);

        return to_route('catalog.services.index');
    }

    public function edit(Service $service): Response
    {
        return Inertia::render('catalog/services/Form', [
            'service' => $service->only(['id', 'code', 'name', 'category_id', 'description', 'standard_price', 'estimated_minutes', 'default_technician_id', 'warranty_days', 'is_active']),
            ...$this->formOptions(),
        ]);
    }

    public function update(ServiceRequest $request, Service $service): RedirectResponse
    {
        $service->update($request->validated());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Service saved.')]);

        return to_route('catalog.services.index');
    }

    /** Inactive services stay on old records but cannot be added to new lines. */
    public function status(Request $request, Service $service): RedirectResponse
    {
        $service->update(['is_active' => $request->boolean('is_active')]);

        Inertia::flash('toast', ['type' => 'success', 'message' => $service->is_active ? __('Service activated.') : __('Service deactivated.')]);

        return back();
    }

    /** @return array<int, array{value: int, label: string}> */
    private function categoryOptions(): array
    {
        return ServiceCategory::query()->orderBy('name')->get(['id', 'name', 'is_active'])
            ->map(fn (ServiceCategory $c) => ['value' => $c->id, 'label' => $c->name.($c->is_active ? '' : ' (inactive)')])->all();
    }

    /** @return array<string, mixed> */
    private function formOptions(): array
    {
        return [
            'categories' => $this->categoryOptions(),
            'technicians' => User::query()->where('is_active', true)->role(RoleName::Technician->value)->orderBy('name')->get(['id', 'name'])
                ->map(fn (User $u) => ['value' => $u->id, 'label' => $u->name])->all(),
        ];
    }
}
