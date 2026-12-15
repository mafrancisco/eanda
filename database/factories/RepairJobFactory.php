<?php

namespace Database\Factories;

use App\Enums\RepairStatus;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Device;
use App\Models\RepairJob;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<RepairJob> */
class RepairJobFactory extends Factory
{
    protected $model = RepairJob::class;

    public function definition(): array
    {
        return [
            'branch_id' => Branch::factory(),
            'organization_id' => fn (array $a) => Branch::withoutGlobalScopes()->findOrFail((int) $a['branch_id'])->organization_id,
            'tracking_number' => fake()->unique()->bothify('???-RJ-######-####'),
            'customer_id' => fn (array $a) => Customer::factory()->create(['organization_id' => Branch::withoutGlobalScopes()->findOrFail((int) $a['branch_id'])->organization_id])->id,
            'device_id' => fn (array $a) => Device::factory()->create(['customer_id' => $a['customer_id']])->id,
            'received_by' => fn (array $a) => User::factory()->create(['organization_id' => $a['organization_id']])->id,
            'status_code' => RepairStatus::Received->value,
            'received_at' => now(),
            'reported_problem' => fake()->sentence(),
            'estimated_cost' => 500,
            'balance' => 500,
            'warranty_days' => 30,
            'priority' => 'normal',
            'customer_snapshot' => [],
            'branch_snapshot' => [],
        ];
    }
}
