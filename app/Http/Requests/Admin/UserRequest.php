<?php

namespace App\Http\Requests\Admin;

use App\Models\User;
use App\Services\UserService;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class UserRequest extends FormRequest
{
    /** Policy responses keep their status, so foreign records give 404. */
    public function authorize(): Response
    {
        $target = $this->route('user');

        return $target instanceof User
            ? Gate::inspect('update', $target)
            : Gate::inspect('create', User::class);
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'username' => Str::lower(trim((string) $this->input('username'))),
            'email' => $this->filled('email') ? Str::lower(trim((string) $this->input('email'))) : null,
        ]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $target = $this->route('user');
        $service = app(UserService::class);
        $roles = $service->assignableRoles($this->user())->pluck('name')->all();
        $branchIds = $service->assignableBranches($this->user())->pluck('id')->all();
        $targetId = $target instanceof User ? $target->id : null;
        $editingSelf = $target instanceof User && $this->user()->is($target);

        return [
            'name' => ['required', 'string', 'max:255'],
            'username' => [
                'required', 'string', 'min:3', 'max:50', 'regex:/^[a-z0-9._-]+$/',
                Rule::unique('users', 'username')->ignore($targetId),
            ],
            'email' => ['nullable', 'email', 'max:255', Rule::unique('users', 'email')->ignore($targetId)],
            'phone' => ['nullable', 'string', 'max:50'],
            'role' => $editingSelf ? ['nullable'] : ['required', 'string', Rule::in($roles)],
            'branch_ids' => ['required', 'array', 'min:1'],
            'branch_ids.*' => ['integer', 'distinct', Rule::in($branchIds)],
            'primary_branch_id' => ['required', 'integer', Rule::in((array) $this->input('branch_ids', []))],
        ];
    }

    public function messages(): array
    {
        return [
            'username.regex' => __('Use lowercase letters, numbers, dots, dashes or underscores only.'),
            'branch_ids.*.in' => __('You cannot assign this branch.'),
            'primary_branch_id.in' => __('The primary branch must be one of the assigned branches.'),
        ];
    }
}
