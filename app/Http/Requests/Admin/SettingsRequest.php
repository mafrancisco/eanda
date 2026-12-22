<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\Concerns\ValidatesOperatingHours;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SettingsRequest extends FormRequest
{
    use ValidatesOperatingHours;

    public const GROUPS = ['business', 'receipt', 'sales', 'purchasing', 'operations'];

    public function authorize(): bool
    {
        return $this->user()->can('organization.manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return match ($this->route('group')) {
            'business' => [
                'name' => ['required', 'string', 'max:255'],
                'legal_name' => ['nullable', 'string', 'max:255'],
                'address' => ['nullable', 'string', 'max:500'],
                'phone' => ['nullable', 'string', 'max:50'],
                'email' => ['nullable', 'email', 'max:255'],
                'website' => ['nullable', 'url:http,https', 'max:255'],
                'registration_info' => ['nullable', 'array'],
                'registration_info.tin' => ['nullable', 'string', 'max:50'],
                'registration_info.business_permit' => ['nullable', 'string', 'max:100'],
                'registration_info.dti_sec' => ['nullable', 'string', 'max:100'],
                'currency' => ['required', 'string', 'size:3', 'alpha'],
                'timezone' => ['required', 'string', Rule::in(timezone_identifiers_list())],
                'logo' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048', 'dimensions:max_width=3000,max_height=3000'],
                'remove_logo' => ['sometimes', 'boolean'],
                // A square picture for the browser tab and phone home screens. Big enough to stay sharp when small.
                'icon' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048', 'dimensions:min_width=128,min_height=128,max_width=3000,max_height=3000'],
                'remove_icon' => ['sometimes', 'boolean'],
            ],
            'receipt' => [
                'header' => ['nullable', 'string', 'max:500'],
                'footer' => ['nullable', 'string', 'max:500'],
                'terms' => ['nullable', 'string', 'max:2000'],
                'paper_size' => ['required', Rule::in(['58mm', '80mm', 'a4'])],
                'show_logo' => ['required', 'boolean'],
                'show_registration' => ['required', 'boolean'],
            ],
            'sales' => [
                'tax_label' => ['required', 'string', 'max:20'],
                'tax_rate' => ['required', 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
                'prices_tax_inclusive' => ['required', 'boolean'],
                'cashier_max_discount_percent' => ['required', 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
                'allow_walk_in_partial_payment' => ['required', 'boolean'],
                'drawer_variance_tolerance' => ['required', 'numeric', 'min:0', 'max:999999.99', 'decimal:0,2'],
                'cashier_expense_limit' => ['required', 'numeric', 'min:0', 'max:999999999.99', 'decimal:0,2'],
                'drawer_unreconciled_hours' => ['required', 'integer', 'min:1', 'max:720'],
                'active_customer_days' => ['required', 'integer', 'min:1', 'max:3650'],
            ],
            'purchasing' => [
                'approval_threshold' => ['required', 'numeric', 'min:0', 'max:999999999.99', 'decimal:0,2'],
            ],
            'operations' => [
                ...$this->operatingHoursRules('operating_hours', required: true),
                'default_warranty_days' => ['required', 'integer', 'min:0', 'max:3650'],
                'warranty_reminder_days' => ['required', 'integer', 'min:0', 'max:365'],
                'warranty_coverage' => ['nullable', 'string', 'max:1000'],
                'warranty_conditions' => ['nullable', 'string', 'max:1000'],
            ],
            default => abort(404),
        };
    }
}
