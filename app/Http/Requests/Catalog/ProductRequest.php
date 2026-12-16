<?php

namespace App\Http\Requests\Catalog;

use App\Models\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('products.manage');
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'sku' => strtoupper(trim((string) $this->input('sku'))),
            'barcode' => ($b = trim((string) $this->input('barcode'))) === '' ? null : $b,
        ]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $organizationId = $this->user()->organization_id;
        $product = $this->route('product');
        $ignore = $product instanceof Product ? $product->id : null;
        $scoped = fn (string $table) => Rule::exists($table, 'id')->where('organization_id', $organizationId);

        return [
            'sku' => ['required', 'string', 'max:60', 'regex:/^[A-Z0-9._\-\/]+$/', Rule::unique('products', 'sku')->where('organization_id', $organizationId)->ignore($ignore)],
            'barcode' => ['nullable', 'string', 'max:60', Rule::unique('products', 'barcode')->where('organization_id', $organizationId)->ignore($ignore)],
            'name' => ['required', 'string', 'max:255'],
            'category_id' => ['required', 'integer', $scoped('product_categories')],
            'brand' => ['nullable', 'string', 'max:100'],
            'supplier_id' => ['nullable', 'integer', Rule::exists('suppliers', 'id')->where('organization_id', $organizationId)->whereNull('deleted_at')],
            'description' => ['nullable', 'string', 'max:2000'],
            'cost_price' => ['nullable', 'decimal:0,2', 'min:0', 'max:999999999.99'],
            'selling_price' => ['required', 'decimal:0,2', 'min:0', 'max:999999999.99'],
            'reorder_level' => ['required', 'integer', 'min:0', 'max:1000000'],
            'unit' => ['required', 'string', 'max:20'],
            'is_serialized' => ['boolean'],
            'is_service_part' => ['boolean'],
            'is_active' => ['boolean'],
            'compatible_model_ids' => ['array', 'max:500'],
            'compatible_model_ids.*' => ['integer', $scoped('device_models')],
            'image' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
            'remove_image' => ['boolean'],
        ];
    }

    public function messages(): array
    {
        return ['sku.regex' => __('The SKU may only contain letters, numbers and . _ - /')];
    }
}
