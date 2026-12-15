<?php

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Organization;
use App\Models\RepairJob;
use App\Models\RepairStatusHistory;
use App\Models\User;
use App\Services\RepairIntakeService;
use Symfony\Component\Process\Process;

it('gives parallel intakes unique, gap-free job numbers and complete records', function () {
    $organization = Organization::factory()->create(['timezone' => 'UTC']);
    $branch = Branch::factory()->for($organization)->create(['code' => 'PAR']);
    $user = User::factory()->create(['organization_id' => $organization->id]);
    $customer = Customer::factory()->create(['organization_id' => $organization->id]);

    $processes = 5;
    $perProcess = 4;
    $code = sprintf(
        'foreach (range(1, %d) as $i) { $job = app(%s::class)->receive(%s::find(%d), %s::find(%d), ['
            .'"customer_mode" => "existing", "customer_id" => %d, "device_mode" => "new", "brand_text" => "Samsung", '
            .'"model_text" => "A15", "reported_problem" => "Parallel intake", "estimated_cost" => "500.00"]); echo $job->tracking_number, "\n"; }',
        $perProcess, RepairIntakeService::class, User::class, $user->id, Branch::class, $branch->id, $customer->id,
    );

    $running = [];
    for ($i = 0; $i < $processes; $i++) {
        $process = new Process([PHP_BINARY, 'artisan', 'tinker', '--execute='.$code], base_path(), [
            'APP_ENV' => 'testing',
            'DB_DATABASE' => config('database.connections.mysql.database'),
            'CACHE_STORE' => 'array',
        ]);
        $process->start();
        $running[] = $process;
    }

    $numbers = [];
    foreach ($running as $process) {
        $process->wait();
        expect($process->getExitCode())->toBe(0, $process->getErrorOutput().$process->getOutput());
        $numbers = array_merge($numbers, array_values(array_filter(array_map('trim', explode("\n", $process->getOutput())), fn ($l) => str_starts_with($l, 'PAR-RJ-'))));
    }

    $total = $processes * $perProcess;
    $suffixes = array_map(fn ($n) => (int) substr($n, -4), $numbers);
    sort($suffixes);

    expect($numbers)->toHaveCount($total)
        ->and(array_unique($numbers))->toHaveCount($total)
        ->and($suffixes)->toBe(range(1, $total));

    // Every job was saved whole: one job and one first history row per number.
    $jobs = RepairJob::withoutGlobalScopes()->where('branch_id', $branch->id)->get();
    expect($jobs)->toHaveCount($total)
        ->and($jobs->pluck('tracking_number')->sort()->values()->all())->toBe(collect($numbers)->sort()->values()->all())
        ->and(RepairStatusHistory::withoutGlobalScopes()->whereIn('repair_job_id', $jobs->pluck('id'))->count())->toBe($total);
});
