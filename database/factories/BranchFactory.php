<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Branch>
 */
class BranchFactory extends Factory
{
    protected $model = Branch::class;

    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'code' => strtoupper(fake()->unique()->lexify('???')),
            'name' => fake()->city().' Branch',
            'address' => fake()->address(),
            'phone' => '09'.fake()->numerify('#########'),
            'is_active' => true,
        ];
    }
}
