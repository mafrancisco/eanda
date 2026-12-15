<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\ServiceCategory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Routes are protected by the services.* permission middleware. */
class ServiceCategoryController extends Controller
{
    public function index(Request $request): Response
    {
        $items = ServiceCategory::query()->withCount('services')->orderBy('name')->get()
            ->map(fn (ServiceCategory $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'parent_id' => null,
                'parent_name' => null,
                'is_active' => $c->is_active,
                'usage_count' => $c->services_count,
            ]);

        return Inertia::render('catalog/Categories', [
            'kind' => 'service',
            'title' => 'Service categories',
            'description' => 'Group repair services, for example Screen, Battery or Software.',
            'items' => $items,
            'can' => ['manage' => $request->user()->can('services.manage')],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        ServiceCategory::create($this->validated($request, null));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Category added.')]);

        return back();
    }

    public function update(Request $request, ServiceCategory $category): RedirectResponse
    {
        $category->update($this->validated($request, $category));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Category saved.')]);

        return back();
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?ServiceCategory $category): array
    {
        return $request->validate([
            'name' => [
                'required', 'string', 'max:255',
                Rule::unique('service_categories', 'name')->where('organization_id', $request->user()->organization_id)->ignore($category?->id),
            ],
            'is_active' => ['boolean'],
        ]);
    }
}
