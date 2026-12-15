<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\ProductCategory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Routes are protected by the products.* permission middleware. */
class ProductCategoryController extends Controller
{
    public function index(Request $request): Response
    {
        $items = ProductCategory::query()->with('parent:id,name')->withCount('products')
            ->orderBy('name')->get()
            ->map(fn (ProductCategory $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'parent_id' => $c->parent_id,
                'parent_name' => $c->parent?->name,
                'is_active' => $c->is_active,
                'usage_count' => $c->products_count,
            ]);

        return Inertia::render('catalog/Categories', [
            'kind' => 'product',
            'title' => 'Product categories',
            'description' => 'Group parts and accessories. A category can sit under one parent category.',
            'items' => $items,
            'can' => ['manage' => $request->user()->can('products.manage')],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        ProductCategory::create($this->validated($request, null));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Category added.')]);

        return back();
    }

    public function update(Request $request, ProductCategory $category): RedirectResponse
    {
        $category->update($this->validated($request, $category));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Category saved.')]);

        return back();
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?ProductCategory $category): array
    {
        $organizationId = $request->user()->organization_id;

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'parent_id' => [
                'nullable', 'integer',
                Rule::exists('product_categories', 'id')->where('organization_id', $organizationId)->whereNull('parent_id'),
                Rule::notIn($category ? [$category->id] : []),
            ],
            'is_active' => ['boolean'],
        ], ['parent_id.exists' => __('Choose a top-level category as the parent.')]);

        $duplicate = ProductCategory::query()->where('name', $data['name'])
            ->where('parent_id', $data['parent_id'] ?? null)
            ->when($category, fn ($q) => $q->whereKeyNot($category->id))->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['name' => __('This category already exists.')]);
        }

        if ($category && ($data['parent_id'] ?? null) && ProductCategory::where('parent_id', $category->id)->exists()) {
            throw ValidationException::withMessages(['parent_id' => __('A category with sub-categories cannot become a sub-category.')]);
        }

        return $data;
    }
}
