<?php

namespace Database\Factories;

use App\Models\Organization;
use App\Models\Service;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Service> */
class ServiceFactory extends Factory
{
    protected $model = Service::class;

    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'code' => strtoupper(fake()->unique()->bothify('SV-###')),
            'name' => fake()->words(3, true),
            'standard_price' => fake()->numberBetween(100, 1500),
            'warranty_days' => 30,
            'is_active' => true,
        ];
    }
}
