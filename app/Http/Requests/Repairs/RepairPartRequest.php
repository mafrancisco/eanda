<?php

namespace App\Http\Requests\Repairs;

use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class RepairPartRequest extends FormRequest
{
    public function authorize(): Response
    {
        return Gate::inspect('recordCharges', $this->route('repair'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('organization_id', $this->user()->organization_id)->where('is_active', true)->whereNull('deleted_at')],
            'quantity' => ['required', 'integer', 'min:1', 'max:1000'],
            'unit_price' => ['nullable', 'decimal:0,2', 'min:0', 'max:999999999.99'],
            'allow_negative' => ['nullable', 'boolean'],
        ];
    }
}
