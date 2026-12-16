<?php

namespace App\Http\Requests\Purchasing;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SupplierProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('suppliers.manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('organization_id', $this->user()->organization_id)->whereNull('deleted_at')],
            'supplier_sku' => ['nullable', 'string', 'max:60'],
            'last_cost' => ['required', 'decimal:0,2', 'min:0', 'max:999999999.99'],
            'lead_time_days' => ['nullable', 'integer', 'min:0', 'max:365'],
        ];
    }
}
