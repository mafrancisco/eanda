<?php

namespace App\Http\Requests\Pos;

use App\Models\Branch;
use Illuminate\Foundation\Http\FormRequest;

class QuoteRequest extends FormRequest
{
    use CartRules;

    public function authorize(): bool
    {
        return $this->user()->can('pos.use');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        // An empty cart is a valid thing to price: it comes to nothing.
        return [...$this->cartRules(), 'items' => ['present', 'array', 'max:100']];
    }

    public function branch(): Branch
    {
        return Branch::query()->findOrFail($this->integer('branch_id'));
    }
}
