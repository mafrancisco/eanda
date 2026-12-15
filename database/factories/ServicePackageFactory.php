<?php

namespace Database\Factories;

use App\Models\Organization;
use App\Models\ServicePackage;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ServicePackage> */
class ServicePackageFactory extends Factory
{
    protected $model = ServicePackage::class;

    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'code' => strtoupper(fake()->unique()->bothify('PK-###')),
            'name' => fake()->words(2, true),
            'price' => fake()->numberBetween(300, 3000),
            'is_active' => true,
        ];
    }
}
