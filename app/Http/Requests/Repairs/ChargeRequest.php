<?php

namespace App\Http\Requests\Repairs;

use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ChargeRequest extends FormRequest
{
    public function authorize(): Response
    {
        return Gate::inspect('recordCharges', $this->route('repair'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'kind' => ['required', 'in:labor,additional'],
            'service_id' => ['nullable', 'integer', Rule::exists('services', 'id')->where('organization_id', $this->user()->organization_id)->whereNull('deleted_at')],
            'description' => ['nullable', 'string', 'max:255'],
            'amount' => ['nullable', 'decimal:0,2', 'min:0.01', 'max:999999999.99'],
        ];
    }
}
