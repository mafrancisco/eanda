<?php

namespace App\Http\Requests\Pos;

use App\Models\Branch;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class CheckoutRequest extends FormRequest
{
    use CartRules;

    public function authorize(): bool
    {
        return $this->user()->can('pos.use');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $org = $this->user()->organization_id;

        return [
            ...$this->cartRules(),
            'customer_id' => ['nullable', 'integer', Rule::exists('customers', 'id')->where('organization_id', $org)->whereNull('deleted_at')],
            'notes' => ['nullable', 'string', 'max:1000'],
            'reason' => ['nullable', 'string', 'max:255'],
            'allow_negative' => ['nullable', 'boolean'],
            'authorizer' => ['nullable', 'array'],
            'authorizer.username' => ['nullable', 'string', 'max:100'],
            'authorizer.password' => ['nullable', 'string', 'max:255'],
            'payments' => ['nullable', 'array', 'max:10'],
            'payments.*.payment_method_id' => ['required', 'integer', Rule::exists('payment_methods', 'id')->where('organization_id', $org)->where('is_active', true)],
            'payments.*.amount' => ['required', 'decimal:0,2', 'min:0.01', 'max:999999999.99'],
            'payments.*.tendered' => ['nullable', 'decimal:0,2', 'min:0', 'max:999999999.99'],
            'payments.*.reference_no' => ['nullable', 'string', 'max:80'],
        ];
    }

    /** @return array<int, \Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isEmpty() && ! $this->user()->canAccessBranch($this->integer('branch_id'))) {
                $validator->errors()->add('branch_id', __('You cannot sell in this branch.'));
            }
        }];
    }

    public function branch(): Branch
    {
        return Branch::query()->findOrFail($this->integer('branch_id'));
    }
}
