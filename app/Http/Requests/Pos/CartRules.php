<?php

namespace App\Http\Requests\Pos;

use Illuminate\Validation\Rule;

/** Validation shared by the quote and the checkout, so both read the cart the same way. */
trait CartRules
{
    /** @return array<string, mixed> */
    protected function cartRules(): array
    {
        $discount = ['nullable', 'array'];
        $discountParts = fn (string $prefix) => [
            "{$prefix}.mode" => ['nullable', 'in:percent,amount'],
            "{$prefix}.value" => ['nullable', 'decimal:0,2', 'min:0', 'max:999999999.99'],
        ];

        return [
            'branch_id' => ['required', 'integer', Rule::exists('branches', 'id')->where('organization_id', $this->user()->organization_id)->where('is_active', true)],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.type' => ['required', 'in:product,service,package,charge'],
            'items.*.id' => ['nullable', 'integer'],
            'items.*.description' => ['nullable', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'items.*.unit_price' => ['nullable', 'decimal:0,2', 'min:0', 'max:999999999.99'],
            'items.*.discount' => $discount,
            ...$discountParts('items.*.discount'),
            'discount' => $discount,
            ...$discountParts('discount'),
        ];
    }
}
