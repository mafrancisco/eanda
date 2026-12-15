<?php

namespace Database\Factories;

use App\Models\Customer;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Customer> */
class CustomerFactory extends Factory
{
    protected $model = Customer::class;

    public function definition(): array
    {
        $phone = '09'.fake()->numerify('#########');

        return [
            'organization_id' => Organization::factory(),
            'customer_code' => 'C-'.fake()->unique()->numerify('######'),
            'full_name' => fake()->name(),
            'phone' => $phone,
            'phone_normalized' => $phone,
            'email' => fake()->boolean(40) ? fake()->safeEmail() : null,
        ];
    }
}
