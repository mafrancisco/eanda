<?php

namespace App\Http\Requests\Admin;

use App\Enums\RoleName;
use App\Http\Requests\Concerns\ValidatesOperatingHours;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Users with branches.manage edit every field. Users with only
 * branches.settings edit contact details, hours and the receipt footer.
 */
class BranchRequest extends FormRequest
{
    use ValidatesOperatingHours;

    /** Policy responses keep their status, so foreign records give 404. */
    public function authorize(): Response
    {
        $branch = $this->route('branch');

        return $branch instanceof Branch
            ? Gate::inspect('updateSettings', $branch)
            : Gate::inspect('create', Branch::class);
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('code')) {
            $this->merge(['code' => strtoupper(trim((string) $this->input('code')))]);
        }
    }

    public function canEditAll(): bool
    {
        $branch = $this->route('branch');

        return $branch instanceof Branch ? $this->user()->can('update', $branch) : true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $branch = $this->route('branch');
        $branchId = $branch instanceof Branch ? $branch->id : null;
        $organizationId = $this->user()->organization_id;

        $rules = [
            'address' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:255'],
            'receipt_footer' => ['nullable', 'string', 'max:500'],
            ...$this->operatingHoursRules('operating_hours'),
        ];

        if ($this->canEditAll()) {
            $rules += [
                'code' => [
                    'required', 'string', 'min:2', 'max:10', 'regex:/^[A-Z0-9]+$/',
                    Rule::unique('branches', 'code')->where('organization_id', $organizationId)->ignore($branchId),
                ],
                'name' => ['required', 'string', 'max:255'],
                'manager_id' => [
                    'nullable', 'integer',
                    function (string $attribute, mixed $value, \Closure $fail) use ($organizationId) {
                        $ok = User::query()->whereKey($value)->where('organization_id', $organizationId)
                            ->where('is_active', true)->role(RoleName::BranchManager->value)->exists();
                        if (! $ok) {
                            $fail(__('The manager must be an active user with the Branch Manager role.'));
                        }
                    },
                ],
            ];
        }

        return $rules;
    }

    public function messages(): array
    {
        return ['code.regex' => __('The code may only contain letters and numbers.')];
    }
}
