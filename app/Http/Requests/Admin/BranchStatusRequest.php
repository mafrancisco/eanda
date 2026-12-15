<?php

namespace App\Http\Requests\Admin;

use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class BranchStatusRequest extends FormRequest
{
    /** Policy responses keep their status, so foreign records give 404. */
    public function authorize(): Response
    {
        return Gate::inspect('update', $this->route('branch'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'is_active' => ['required', 'boolean'],
            'reason' => ['required_if:is_active,false', 'nullable', 'string', 'max:500'],
        ];
    }
}
