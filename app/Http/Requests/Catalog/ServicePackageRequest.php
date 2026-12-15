<?php

namespace App\Http\Requests\Catalog;

use App\Models\ServicePackage;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ServicePackageRequest extends FormRequest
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
        $package = $this->route('package');

        return [
            'code' => ['required', 'string', 'max:30', 'regex:/^[A-Z0-9._\-]+$/', Rule::unique('service_packages', 'code')->where('organization_id', $organizationId)->ignore($package instanceof ServicePackage ? $package->id : null)],
            'name' => ['required', 'string', 'max:255'],
            'price' => ['required', 'decimal:0,2', 'min:0', 'max:999999999.99'],
            'is_active' => ['boolean'],
            'items' => ['required', 'array', 'min:1', 'max:30'],
            'items.*.type' => ['required', 'in:service,product'],
            'items.*.id' => ['required', 'integer', 'distinct:strict'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:999'],
        ];
    }

    /** @return array<int, \Closure(Validator): void> */
    public function after(): array
    {
        return [function ($validator) {
            $organizationId = $this->user()->organization_id;

            foreach ((array) $this->input('items', []) as $i => $item) {
                $table = ($item['type'] ?? null) === 'product' ? 'products' : 'services';
                $exists = DB::table($table)->where('id', $item['id'] ?? 0)
                    ->where('organization_id', $organizationId)->whereNull('deleted_at')->exists();

                if (! $exists) {
                    $validator->errors()->add("items.{$i}.id", __('This item no longer exists.'));
                }
            }
        }];
    }
}
