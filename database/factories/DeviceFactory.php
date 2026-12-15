<?php

namespace Database\Factories;

use App\Models\Customer;
use App\Models\Device;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Device> */
class DeviceFactory extends Factory
{
    protected $model = Device::class;

    public function definition(): array
    {
        return [
            'organization_id' => fn (array $attrs) => Customer::findOrFail((int) $attrs['customer_id'])->organization_id,
            'customer_id' => Customer::factory(),
            'brand_text' => fake()->randomElement(['Samsung', 'Apple', 'Oppo', 'Xiaomi', 'Vivo']),
            'model_text' => fake()->bothify('Model ??-###'),
            'imei' => fake()->numerify('###############'),
            'color' => fake()->safeColorName(),
        ];
    }
}
