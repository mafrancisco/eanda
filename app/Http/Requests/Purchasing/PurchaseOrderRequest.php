<?php

namespace App\Http\Requests\Purchasing;

use App\Models\Branch;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** Creating or editing a draft purchase order. On edit the branch cannot change, so branch_id is ignored. */
class PurchaseOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('purchase-orders.create');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $org = $this->user()->organization_id;

        return [
            'branch_id' => [$this->isMethod('POST') ? 'required' : 'nullable', 'integer', Rule::exists('branches', 'id')->where('organization_id', $org)->where('is_active', true)],
            'supplier_id' => ['required', 'integer', Rule::exists('suppliers', 'id')->where('organization_id', $org)->where('is_active', true)->whereNull('deleted_at')],
            'expected_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer', 'distinct', Rule::exists('products', 'id')->where('organization_id', $org)->where('is_active', true)->whereNull('deleted_at')],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'items.*.unit_cost' => ['required', 'decimal:0,2', 'min:0', 'max:9999999999'],
        ];
    }

    /** @return array<int, \Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($this->isMethod('POST') && $validator->errors()->isEmpty() && ! $this->user()->canAccessBranch($this->integer('branch_id'))) {
                $validator->errors()->add('branch_id', __('You cannot order for this branch.'));
            }
        }];
    }

    public function branch(): Branch
    {
        return Branch::query()->findOrFail($this->integer('branch_id'));
    }

    /** @return array{supplier_id: int, expected_at: string|null, notes: string|null} */
    public function orderHeader(): array
    {
        return [
            'supplier_id' => $this->integer('supplier_id'),
            'expected_at' => $this->validated('expected_at'),
            'notes' => $this->validated('notes'),
        ];
    }
}
