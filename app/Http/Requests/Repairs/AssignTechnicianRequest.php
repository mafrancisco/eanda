<?php

namespace App\Http\Requests\Repairs;

use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class AssignTechnicianRequest extends FormRequest
{
    public function authorize(): Response
    {
        return Gate::inspect('view', $this->route('repair'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['technician_id' => ['nullable', 'integer']];
    }
}
