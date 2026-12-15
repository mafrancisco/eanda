<?php

use App\Models\Customer;
use App\Models\Device;
use App\Models\Product;
use App\Models\RepairJob;
use App\Models\RepairStatusHistory;
use App\Models\Service;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('builds the Phase 3 factories and relations', function () {
    $s = scenario();
    $job = RepairJob::factory()->create(['branch_id' => $s->a->id, 'received_by' => $s->managerA->id]);

    expect($job->customer)->toBeInstanceOf(Customer::class)
        ->and($job->device)->toBeInstanceOf(Device::class)
        ->and($job->organization_id)->toBe($s->organization->id)
        ->and(Product::factory()->create(['organization_id' => $s->organization->id])->category)->not->toBeNull()
        ->and(Service::factory()->create(['organization_id' => $s->organization->id])->code)->toStartWith('SV-');
});

it('encrypts the device passcode and hides it from serialization', function () {
    $s = scenario();
    $job = RepairJob::factory()->create(['branch_id' => $s->a->id, 'device_passcode' => '4321']);

    expect(DB::table('repair_jobs')->where('id', $job->id)->value('device_passcode'))->not->toContain('4321')
        ->and($job->fresh()->device_passcode)->toBe('4321')
        ->and($job->toArray())->not->toHaveKey('device_passcode');
});

it('keeps repair status history append-only', function () {
    $s = scenario();
    $job = RepairJob::factory()->create(['branch_id' => $s->a->id, 'received_by' => $s->managerA->id]);
    $history = (new RepairStatusHistory([
        'branch_id' => $s->a->id, 'repair_job_id' => $job->id,
        'new_status' => 'received', 'changed_by' => $s->managerA->id,
    ]))->forceFill(['organization_id' => $s->organization->id]);
    $history->save();

    expect(fn () => DB::table('repair_status_histories')->where('id', $history->id)->update(['remarks' => 'x']))
        ->toThrow(QueryException::class, 'append-only')
        ->and(fn () => DB::table('repair_status_histories')->where('id', $history->id)->delete())
        ->toThrow(QueryException::class, 'append-only');
});

it('rejects duplicate product SKUs inside one organization only', function () {
    $s = scenario();
    Product::factory()->create(['organization_id' => $s->organization->id, 'sku' => 'DUP-1']);

    expect(fn () => Product::factory()->create(['organization_id' => $s->organization->id, 'sku' => 'DUP-1']))
        ->toThrow(QueryException::class);

    Product::factory()->create(['sku' => 'DUP-1']);
    expect(Product::withoutGlobalScopes()->where('sku', 'DUP-1')->count())->toBe(2);
});
