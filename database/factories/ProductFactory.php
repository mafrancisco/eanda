<?php

namespace Database\Factories;

use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Product> */
class ProductFactory extends Factory
{
    protected $model = Product::class;

    public function definition(): array
    {
        $cost = fake()->numberBetween(50, 2000);

        return [
            'organization_id' => Organization::factory(),
            'sku' => strtoupper(fake()->unique()->bothify('SKU-####??')),
            'name' => fake()->words(3, true),
            'category_id' => fn (array $attrs) => ProductCategory::factory()->create(['organization_id' => $attrs['organization_id']])->id,
            'cost_price' => $cost,
            'selling_price' => $cost * 1.5,
            'reorder_level' => 3,
            'unit' => 'pc',
            'is_service_part' => true,
            'is_active' => true,
        ];
    }
}
