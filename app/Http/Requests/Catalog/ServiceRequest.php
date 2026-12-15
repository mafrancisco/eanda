<?php

namespace App\Http\Requests\Catalog;

use App\Enums\RoleName;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ServiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('services.manage');
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['code' => strtoupper(trim((string) $this->input('code')))]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $organizationId = $this->user()->organization_id;
        $service = $this->route('service');

        return [
            'code' => ['required', 'string', 'max:30', 'regex:/^[A-Z0-9._\-]+$/', Rule::unique('services', 'code')->where('organization_id', $organizationId)->ignore($service instanceof Service ? $service->id : null)],
            'name' => ['required', 'string', 'max:255'],
            'category_id' => ['nullable', 'integer', Rule::exists('service_categories', 'id')->where('organization_id', $organizationId)],
            'description' => ['nullable', 'string', 'max:2000'],
            'standard_price' => ['required', 'decimal:0,2', 'min:0', 'max:999999999.99'],
            'estimated_minutes' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'default_technician_id' => [
                'nullable', 'integer',
                function (string $attribute, mixed $value, \Closure $fail) use ($organizationId) {
                    $ok = User::query()->whereKey($value)->where('organization_id', $organizationId)
                        ->where('is_active', true)->role(RoleName::Technician->value)->exists();
                    if (! $ok) {
                        $fail(__('Choose an active technician.'));
                    }
                },
            ],
            'warranty_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'is_active' => ['boolean'],
        ];
    }

    public function messages(): array
    {
        return ['code.regex' => __('The code may only contain letters, numbers and . _ -')];
    }
}
