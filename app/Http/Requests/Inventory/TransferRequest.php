<?php

namespace App\Http\Requests\Inventory;

use App\Models\Branch;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class TransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('transfers.request');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $org = $this->user()->organization_id;
        $branch = Rule::exists('branches', 'id')->where('organization_id', $org)->where('is_active', true)->whereNull('deleted_at');

        return [
            'from_branch_id' => ['required', 'integer', $branch],
            'to_branch_id' => ['required', 'integer', 'different:from_branch_id', $branch],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer', 'distinct', Rule::exists('products', 'id')->where('organization_id', $org)->where('is_active', true)->whereNull('deleted_at')],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
        ];
    }

    /** @return array<int, \Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $user = $this->user();
            // You may ask for stock into your own branch, or send stock out of it. Not arrange two other branches.
            if (! $user->canAccessBranch($this->integer('from_branch_id')) && ! $user->canAccessBranch($this->integer('to_branch_id'))) {
                $validator->errors()->add('to_branch_id', __('One of the two branches must be a branch you work in.'));
            }
        }];
    }

    public function from(): Branch
    {
        return Branch::query()->withoutGlobalScopes()->findOrFail($this->integer('from_branch_id'));
    }

    public function to(): Branch
    {
        return Branch::query()->withoutGlobalScopes()->findOrFail($this->integer('to_branch_id'));
    }
}
