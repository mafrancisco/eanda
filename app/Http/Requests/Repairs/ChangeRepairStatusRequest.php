<?php

namespace App\Http\Requests\Repairs;

use App\Enums\RepairStatus;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ChangeRepairStatusRequest extends FormRequest
{
    /** Permission for the specific change is checked by the action. */
    public function authorize(): Response
    {
        return Gate::inspect('view', $this->route('repair'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'status' => ['required', Rule::enum(RepairStatus::class)],
            'from' => ['required', Rule::enum(RepairStatus::class)],
            'remarks' => ['nullable', 'string', 'max:500'],
            'confirm_name' => ['nullable', 'string', 'max:255'],
            'override_balance' => ['sometimes', 'boolean'],
            'warranty_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
        ];
    }
}
