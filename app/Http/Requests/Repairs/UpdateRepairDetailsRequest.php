<?php

namespace App\Http\Requests\Repairs;

use App\Models\RepairJob;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class UpdateRepairDetailsRequest extends FormRequest
{
    public function authorize(): Response
    {
        return Gate::inspect('update', $this->route('repair'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        /** @var RepairJob $repair */
        $repair = $this->route('repair');
        $currentDue = $repair->estimated_completion_at?->toDateString();

        return [
            'reported_problem' => ['required', 'string', 'max:2000'],
            'device_condition' => ['nullable', 'string', 'max:2000'],
            'physical_damage' => ['nullable', 'string', 'max:2000'],
            'accessories_received' => ['nullable', 'string', 'max:1000'],
            'priority' => ['required', 'in:normal,urgent'],
            'estimated_completion_at' => [
                'nullable', 'date_format:Y-m-d',
                // A due date already in the past may stay as it is. A new date cannot be in the past.
                fn (string $attribute, mixed $value, \Closure $fail) => $value !== null && $value !== $currentDue && $value < now()->toDateString()
                    ? $fail(__('The due date cannot be in the past.'))
                    : null,
            ],
            'imei' => ['nullable', 'string', 'regex:/^[0-9]{14,16}$/'],
            'serial_number' => ['nullable', 'string', 'max:60', 'regex:/^[A-Za-z0-9\-_\/.]+$/'],
            'color' => ['nullable', 'string', 'max:50'],
        ];
    }
}
