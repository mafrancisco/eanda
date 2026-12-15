<?php

namespace App\Http\Requests\Customers;

use App\Models\Customer;
use App\Support\PhoneNumber;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class CustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        $customer = $this->route('customer');

        return $customer instanceof Customer
            ? Gate::allows('update', $customer)
            : Gate::allows('create', Customer::class);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'full_name' => ['required', 'string', 'max:255'],
            'phone' => [
                'required', 'string', 'max:50', 'regex:/^[0-9+\-\s().]+$/',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if (strlen(PhoneNumber::normalize((string) $value)) < 7) {
                        $fail(__('Enter a valid phone number.'));
                    }
                },
            ],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'confirm_duplicate' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return ['phone.regex' => __('Enter a valid phone number.')];
    }
}
