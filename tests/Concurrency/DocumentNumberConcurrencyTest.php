<?php

use App\Enums\DocumentType;
use App\Models\Branch;
use App\Models\Organization;
use App\Services\DocumentNumberService;
use Symfony\Component\Process\Process;

it('issues unique, gap-free numbers across parallel processes', function () {
    $organization = Organization::factory()->create(['timezone' => 'UTC']);
    $branch = Branch::factory()->for($organization)->create(['code' => 'CCC']);

    $processes = 6;
    $perProcess = 5;
    $code = sprintf(
        'foreach (range(1, %d) as $i) { echo app(%s::class)->next(%s::RepairJob, %s::find(%d)), "\n"; }',
        $perProcess,
        DocumentNumberService::class,
        DocumentType::class,
        Branch::class,
        $branch->id,
    );

    $running = [];
    for ($i = 0; $i < $processes; $i++) {
        $p = new Process([PHP_BINARY, 'artisan', 'tinker', '--execute='.$code], base_path(), [
            'APP_ENV' => 'testing',
            'DB_DATABASE' => config('database.connections.mysql.database'),
            'CACHE_STORE' => 'array',
        ]);
        $p->start();
        $running[] = $p;
    }

    $numbers = [];
    foreach ($running as $p) {
        $p->wait();
        expect($p->getExitCode())->toBe(0, $p->getErrorOutput().$p->getOutput());
        $numbers = array_merge($numbers, array_filter(array_map('trim', explode("\n", $p->getOutput()))));
    }

    $total = $processes * $perProcess;
    expect($numbers)->toHaveCount($total)
        ->and(array_unique($numbers))->toHaveCount($total);

    $suffixes = array_map(fn ($n) => (int) substr($n, -4), $numbers);
    sort($suffixes);
    expect($suffixes)->toBe(range(1, $total));
});
