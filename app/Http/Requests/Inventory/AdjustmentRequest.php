<?php

namespace App\Http\Requests\Inventory;

use App\Enums\AdjustmentReason;
use App\Models\Branch;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class AdjustmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $reason = AdjustmentReason::tryFrom((string) $this->input('reason'));

        // An unknown reason is reported by validation. A known one needs its own permission.
        return $reason === null || $this->user()->can($reason->permission());
    }

    public function reason(): AdjustmentReason
    {
        return AdjustmentReason::from((string) $this->input('reason'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $org = $this->user()->organization_id;
        $reason = AdjustmentReason::tryFrom((string) $this->input('reason'));
        $correction = $reason === AdjustmentReason::Correction;

        return [
            'branch_id' => ['required', 'integer', Rule::exists('branches', 'id')->where('organization_id', $org)->where('is_active', true)],
            'reason' => ['required', Rule::enum(AdjustmentReason::class)],
            // Anything a manager must approve has to explain itself.
            'notes' => [$reason?->requiresApproval() ? 'required' : 'nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer', 'distinct', Rule::exists('products', 'id')->where('organization_id', $org)->whereNull('deleted_at')],
            // A correction says which way with the sign. Every other reason has a fixed direction.
            'items.*.quantity' => ['required', 'integer', $correction ? 'not_in:0' : 'min:1', 'between:-1000000,1000000'],
            'items.*.unit_cost' => ['nullable', 'decimal:0,4', 'min:0', 'max:9999999999'],
        ];
    }

    /** @return array<int, \Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isEmpty() && ! $this->user()->canAccessBranch($this->integer('branch_id'))) {
                $validator->errors()->add('branch_id', __('You cannot adjust stock in this branch.'));
            }
        }];
    }

    public function branch(): Branch
    {
        return Branch::query()->findOrFail($this->integer('branch_id'));
    }
}
