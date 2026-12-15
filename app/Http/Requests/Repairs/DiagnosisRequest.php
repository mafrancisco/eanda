<?php

namespace App\Http\Requests\Repairs;

use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class DiagnosisRequest extends FormRequest
{
    public function authorize(): Response
    {
        return Gate::inspect('diagnose', $this->route('repair'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'diagnosis' => ['required', 'string', 'max:2000'],
            'procedure_notes' => ['nullable', 'string', 'max:2000'],
            'recommended_action' => ['nullable', 'string', 'max:2000'],
            'estimated_cost' => ['nullable', 'decimal:0,2', 'min:0', 'max:999999999.99'],
        ];
    }
}
