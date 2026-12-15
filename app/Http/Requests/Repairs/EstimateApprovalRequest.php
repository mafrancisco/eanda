<?php

namespace App\Http\Requests\Repairs;

use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class EstimateApprovalRequest extends FormRequest
{
    public function authorize(): Response
    {
        return Gate::inspect('approveEstimate', $this->route('repair'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['note' => ['required', 'string', 'max:500']];
    }
}
