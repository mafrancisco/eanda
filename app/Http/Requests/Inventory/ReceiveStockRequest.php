<?php

namespace App\Http\Requests\Inventory;

use App\Models\Branch;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ReceiveStockRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('inventory.receive');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $org = $this->user()->organization_id;

        return [
            'branch_id' => ['required', 'integer', Rule::exists('branches', 'id')->where('organization_id', $org)->where('is_active', true)],
            // Receipts against a purchase order come later. Stock arriving without one must say why.
            'reason' => ['required', 'string', 'max:500'],
            'supplier_id' => ['nullable', 'integer', Rule::exists('suppliers', 'id')->where('organization_id', $org)->whereNull('deleted_at')],
            'supplier_invoice_no' => ['nullable', 'string', 'max:60'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer', 'distinct', Rule::exists('products', 'id')->where('organization_id', $org)->where('is_active', true)->whereNull('deleted_at')],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'items.*.unit_cost' => ['required', 'decimal:0,4', 'min:0', 'max:9999999999'],
        ];
    }

    /** @return array<int, \Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isEmpty() && ! $this->user()->canAccessBranch($this->integer('branch_id'))) {
                $validator->errors()->add('branch_id', __('You cannot receive stock in this branch.'));
            }
        }];
    }

    public function branch(): Branch
    {
        return Branch::query()->findOrFail($this->integer('branch_id'));
    }
}
