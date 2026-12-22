<?php

namespace App\Http\Requests\Repairs;

use App\Models\Branch;
use App\Models\Customer;
use App\Services\CustomerService;
use App\Services\RepairIntakeService;
use App\Support\PhoneNumber;
use App\Support\Technicians;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class RepairIntakeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('repairs.create');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $organizationId = $this->user()->organization_id;
        $newCustomer = $this->input('customer_mode') === 'new';
        $existingDevice = ! $newCustomer && $this->input('device_mode') === 'existing';

        return [
            'branch_id' => ['required', 'integer', Rule::exists('branches', 'id')->where('organization_id', $organizationId)->where('is_active', true)],

            'customer_mode' => ['required', 'in:existing,new'],
            'customer_id' => [Rule::requiredIf(! $newCustomer), 'nullable', 'integer', Rule::exists('customers', 'id')->where('organization_id', $organizationId)->whereNull('deleted_at')],
            'new_customer_name' => [Rule::requiredIf($newCustomer), 'nullable', 'string', 'max:255'],
            'new_customer_phone' => [
                Rule::requiredIf($newCustomer), 'nullable', 'string', 'max:50', 'regex:/^[0-9+\-\s().]+$/',
                function (string $attribute, mixed $value, \Closure $fail) use ($newCustomer) {
                    if ($newCustomer && strlen(PhoneNumber::normalize((string) $value)) < 7) {
                        $fail(__('Enter a valid phone number.'));
                    }
                },
            ],
            'new_customer_email' => ['nullable', 'email', 'max:255'],
            'confirm_duplicate' => ['sometimes', 'boolean'],

            'device_mode' => ['required', 'in:existing,new'],
            'device_id' => [Rule::requiredIf($existingDevice), 'nullable', 'integer'],
            'brand_text' => [Rule::requiredIf(! $existingDevice), 'nullable', 'string', 'max:255'],
            'model_text' => [Rule::requiredIf(! $existingDevice), 'nullable', 'string', 'max:255'],
            'imei' => ['nullable', 'string', 'regex:/^[0-9]{14,16}$/'],
            'serial_number' => ['nullable', 'string', 'max:60', 'regex:/^[A-Za-z0-9\-_\/.]+$/'],
            'color' => ['nullable', 'string', 'max:50'],

            'reported_problem' => ['required', 'string', 'max:2000'],
            'device_condition' => ['nullable', 'string', 'max:2000'],
            'physical_damage' => ['nullable', 'string', 'max:2000'],
            'accessories_received' => ['nullable', 'string', 'max:1000'],
            'device_passcode' => ['nullable', 'string', 'max:100'],
            'initial_diagnosis' => ['nullable', 'string', 'max:2000'],

            'estimated_cost' => ['nullable', 'decimal:0,2', 'min:0', 'max:999999999.99'],

            // An optional down payment, taken with the device. It needs the right to accept payments.
            'down_payment' => ['nullable', 'decimal:0,2', 'min:0', 'max:999999999.99'],
            'payment_method_id' => [Rule::requiredIf((float) $this->input('down_payment') > 0), 'nullable', 'integer', Rule::exists('payment_methods', 'id')->where('organization_id', $organizationId)->where('is_active', true)],
            'tendered' => ['nullable', 'decimal:0,2', 'min:0', 'max:999999999.99'],
            'reference_no' => ['nullable', 'string', 'max:80'],
            'estimated_completion_at' => ['nullable', 'date', 'after_or_equal:today'],
            'priority' => ['nullable', 'in:normal,urgent'],
            'technician_id' => [
                'nullable', 'integer',
                function (string $attribute, mixed $value, \Closure $fail) use ($organizationId) {
                    $ok = Technicians::forBranch($this->integer('branch_id'), $organizationId)->whereKey($value)->exists();
                    if (! $ok) {
                        $fail(__('Choose an active technician assigned to this branch.'));
                    }
                },
            ],

            'photos' => ['array', 'max:'.RepairIntakeService::MAX_PHOTOS],
            'photos.*' => ['file', 'mimes:png,jpg,jpeg,webp', 'max:5120'],
        ];
    }

    /** @return array<int, \Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $user = $this->user();
            $branch = Branch::query()->findOrFail($this->integer('branch_id'));

            if ((float) $this->input('down_payment') > 0 && ! $user->can('payments.accept')) {
                $validator->errors()->add('down_payment', __('You cannot accept payments.'));

                return;
            }

            // The user must be able to work in the chosen branch.
            if (! $user->canAccessBranch($branch)) {
                $validator->errors()->add('branch_id', __('You cannot receive devices in this branch.'));

                return;
            }

            if ($this->input('customer_mode') === 'existing' && $this->input('device_mode') === 'existing') {
                $owns = Customer::query()->whereKey($this->input('customer_id'))
                    ->whereHas('devices', fn ($q) => $q->whereKey($this->input('device_id')))->exists();
                if (! $owns) {
                    $validator->errors()->add('device_id', __('Choose one of this customer\'s devices.'));
                }
            }

            if ($this->input('customer_mode') === 'new' && ! $this->boolean('confirm_duplicate')) {
                $matches = app(CustomerService::class)->duplicatesOf((string) $this->input('new_customer_phone'));
                if ($matches->isNotEmpty()) {
                    $validator->errors()->add('confirm_duplicate', __('A customer with this phone number already exists: :names. Select them, or confirm this is a different person.', [
                        'names' => $matches->map(fn (Customer $c) => "{$c->full_name} ({$c->customer_code})")->implode(', '),
                    ]));
                }
            }
        }];
    }

    /**
     * Validated data. Users without repairs.assign cannot choose a technician.
     *
     * @return array<string, mixed>
     */
    public function intakeData(): array
    {
        $data = $this->safe()->except(['photos']);

        if (! $this->user()->can('repairs.assign')) {
            $data['technician_id'] = null;
        }

        return $data;
    }
}
