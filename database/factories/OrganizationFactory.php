<?php

namespace Database\Factories;

use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Organization>
 */
class OrganizationFactory extends Factory
{
    protected $model = Organization::class;

    public function definition(): array
    {
        return [
            'name' => fake()->company().' Phone Repair',
            'address' => fake()->address(),
            'phone' => '02'.fake()->numerify('########'),
            'email' => fake()->companyEmail(),
            'currency' => 'PHP',
            'timezone' => 'Asia/Manila',
            'is_active' => true,
        ];
    }
}
