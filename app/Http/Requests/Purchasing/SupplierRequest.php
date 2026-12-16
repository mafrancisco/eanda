<?php

namespace App\Http\Requests\Purchasing;

use App\Models\Supplier;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SupplierRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('suppliers.manage');
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['code' => strtoupper(trim((string) $this->input('code')))]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $supplier = $this->route('supplier');
        $ignore = $supplier instanceof Supplier ? $supplier->id : null;

        return [
            // Codes stay reserved after a supplier is deleted, so an old document never points at a new supplier.
            'code' => ['required', 'string', 'max:30', 'regex:/^[A-Z0-9._\-]+$/', Rule::unique('suppliers', 'code')->where('organization_id', $this->user()->organization_id)->ignore($ignore)],
            'name' => ['required', 'string', 'max:255'],
            'contact_person' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50', 'regex:/^[0-9+\-\s().]+$/'],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:500'],
            'payment_terms' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['boolean'],
        ];
    }

    public function messages(): array
    {
        return ['code.regex' => __('The code may only contain letters, numbers and . _ -')];
    }
}
