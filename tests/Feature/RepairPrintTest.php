<?php

use App\Models\Customer;
use App\Models\RepairJob;
use App\Services\SettingsService;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    $this->s = scenario();
    $this->s->organization->update(['timezone' => 'UTC', 'name' => 'FixPoint Mobile', 'legal_name' => 'FixPoint Mobile Repair Inc.']);
    $this->intake = fn (array $o = []) => $this->actingAs($this->s->cashierA)->post(route('repairs.store'), [
        'branch_id' => $this->s->a->id,
        'customer_mode' => 'new', 'new_customer_name' => 'Maria Santos', 'new_customer_phone' => '09171234567',
        'device_mode' => 'new', 'brand_text' => 'Samsung', 'model_text' => 'Galaxy A12', 'imei' => '356789012345678',
        'reported_problem' => 'Cracked screen', 'estimated_cost' => '1500.00', 'device_passcode' => 'SECRET-5521',
        'accessories_received' => 'Charger', 'estimated_completion_at' => now()->addDays(3)->toDateString(), ...$o,
    ]);
    $this->print = fn ($user, RepairJob $job, string $doc = 'service-order', array $q = []) => $this->actingAs($user)->get(route('repairs.print', [$job, $doc, ...$q]));
});

it('prints a service order with the job, customer, device, terms and a barcode', function () {
    ($this->intake)();
    $job = RepairJob::firstOrFail();

    $html = ($this->print)($this->s->cashierA, $job)->assertOk()->getContent();

    expect($html)->toContain('SERVICE ORDER')->toContain($job->tracking_number)->toContain('Maria Santos')->toContain('09171234567')
        ->toContain('Samsung Galaxy A12')->toContain('356789012345678')->toContain('Cracked screen')->toContain('Charger')
        ->toContain('₱1,500.00')->toContain('FixPoint Mobile Repair Inc.')->toContain('Customer signature')
        ->toContain('<svg')->toContain('aria-label="Barcode '.$job->tracking_number.'"')
        ->toContain('Present this document when claiming the device');
});

it('never prints the passcode, only whether one was given', function () {
    ($this->intake)();
    $job = RepairJob::firstOrFail();

    foreach (['service-order', 'claim-stub'] as $doc) {
        $html = ($this->print)($this->s->cashierA, $job, $doc)->getContent();
        expect($html)->not->toContain('SECRET-5521');
    }
    expect(($this->print)($this->s->cashierA, $job)->getContent())->toContain('Passcode: provided by customer');

    $job->forceFill(['device_passcode' => null])->save();
    expect(($this->print)($this->s->cashierA, $job)->getContent())->toContain('Passcode: not provided');
});

it('prints a shorter claim stub with the job number, barcode and balance', function () {
    ($this->intake)();
    $job = RepairJob::firstOrFail();

    $html = ($this->print)($this->s->cashierA, $job, 'claim-stub')->assertOk()->getContent();

    expect($html)->toContain('CLAIM STUB')->toContain($job->tracking_number)->toContain('<svg')->toContain('Balance due')->toContain('₱1,500.00')
        ->not->toContain('Customer signature')->not->toContain('Cracked screen');
});

it('lays out for 58 mm, 80 mm and A4 paper and defaults to the receipt setting', function () {
    ($this->intake)();
    $job = RepairJob::firstOrFail();

    expect(($this->print)($this->s->cashierA, $job, 'service-order', ['size' => '58mm'])->getContent())->toContain('size: 58mm auto');
    expect(($this->print)($this->s->cashierA, $job, 'service-order', ['size' => '80mm'])->getContent())->toContain('size: 80mm auto');
    expect(($this->print)($this->s->cashierA, $job, 'service-order', ['size' => 'a4'])->getContent())->toContain('size: A4');

    // No size given: the receipt setting (80 mm by default).
    expect(($this->print)($this->s->cashierA, $job)->getContent())->toContain('size: 80mm auto');
    app(SettingsService::class)->update($this->s->organization, 'receipt', ['paper_size' => '58mm']);
    expect(($this->print)($this->s->cashierA, $job)->getContent())->toContain('size: 58mm auto');
});

it('rejects unknown paper sizes and documents', function () {
    ($this->intake)();
    $job = RepairJob::firstOrFail();

    ($this->print)($this->s->cashierA, $job, 'service-order', ['size' => 'letter'])->assertStatus(422);
    ($this->print)($this->s->cashierA, $job, 'invoice')->assertNotFound();
});

it('prints from the snapshot taken at intake, not from today\'s settings', function () {
    ($this->intake)();
    $job = RepairJob::firstOrFail();
    app(SettingsService::class)->update($this->s->organization, 'receipt', ['terms' => 'NEW TERMS AFTER INTAKE', 'footer' => 'NEW FOOTER']);

    // Business, customer and branch details change after the device was received.
    $this->s->organization->update(['legal_name' => 'Renamed Business Corp.', 'name' => 'Renamed']);
    $job->customer->update(['full_name' => 'Someone Else']);
    $this->s->a->update(['name' => 'Moved Branch']);

    $html = ($this->print)($this->s->cashierA, $job->fresh())->getContent();

    expect($html)->toContain('FixPoint Mobile Repair Inc.')->toContain('Maria Santos')->toContain('Alpha')
        ->not->toContain('Renamed Business Corp.')->not->toContain('Someone Else')->not->toContain('Moved Branch')
        ->not->toContain('NEW TERMS AFTER INTAKE')->not->toContain('NEW FOOTER');
});

it('takes receipt texts into the snapshot at intake', function () {
    app(SettingsService::class)->update($this->s->organization, 'receipt', ['header' => 'Open daily 9 to 6', 'terms' => 'Custom terms apply.', 'footer' => 'Salamat po!']);
    ($this->intake)();
    $job = RepairJob::firstOrFail();

    expect($job->business_snapshot['receipt']['terms'])->toBe('Custom terms apply.')->and($job->business_snapshot['name'])->toBe('FixPoint Mobile');
    $html = ($this->print)($this->s->cashierA, $job)->getContent();
    expect($html)->toContain('Open daily 9 to 6')->toContain('Custom terms apply.')->toContain('Salamat po!')->not->toContain('Present this document when claiming');
});

it('falls back to current business details for jobs without a snapshot', function () {
    $job = RepairJob::factory()->create(['branch_id' => $this->s->a->id, 'business_snapshot' => null, 'customer_snapshot' => [], 'branch_snapshot' => []]);

    $html = ($this->print)($this->s->cashierA, $job)->assertOk()->getContent();

    expect($html)->toContain('FixPoint Mobile Repair Inc.')->toContain(e($job->customer->full_name))->toContain($job->tracking_number);
});

it('records every print in the audit trail', function () {
    ($this->intake)();
    $job = RepairJob::firstOrFail();

    ($this->print)($this->s->cashierA, $job, 'service-order', ['size' => 'a4']);
    ($this->print)($this->s->cashierA, $job, 'claim-stub', ['size' => '58mm']);

    $rows = DB::table('audit_logs')->where('event', 'repair_job.printed')->orderBy('id')->get();
    expect($rows)->toHaveCount(2)->and($rows[0]->user_id)->toBe($this->s->cashierA->id)
        ->and(json_decode($rows[0]->new_values, true))->toEqual(['document' => 'service-order', 'size' => 'a4'])
        ->and(json_decode($rows[1]->new_values, true))->toEqual(['document' => 'claim-stub', 'size' => '58mm']);
});

it('limits printing by role, assignment and branch', function () {
    $job = RepairJob::factory()->create(['branch_id' => $this->s->a->id, 'technician_id' => $this->s->technicianA->id]);
    $unassigned = RepairJob::factory()->create(['branch_id' => $this->s->a->id]);

    ($this->print)($this->s->technicianA, $job)->assertOk();
    ($this->print)($this->s->technicianA, $unassigned)->assertNotFound();
    ($this->print)($this->s->managerA, $unassigned)->assertOk();
    ($this->print)($this->s->cashierB, $job)->assertNotFound();
    ($this->print)($this->s->inventoryA, $job)->assertForbidden();
    ($this->print)($this->s->owner, RepairJob::factory()->create())->assertNotFound();

    auth()->logout();
    $this->get(route('repairs.print', [$job, 'service-order']))->assertRedirect();
});

it('offers the print buttons only to users who may print', function () {
    $job = RepairJob::factory()->create(['branch_id' => $this->s->a->id, 'technician_id' => $this->s->technicianA->id]);

    $this->actingAs($this->s->cashierA)->get(route('repairs.show', $job))
        ->assertInertia(fn ($p) => $p->where('can.print', true)->where('paperSize', '80mm'));
});

it('marks an urgent job and a warranty claim on the service order', function () {
    $original = RepairJob::factory()->create(['branch_id' => $this->s->a->id]);
    $claim = RepairJob::factory()->create(['branch_id' => $this->s->a->id, 'priority' => 'urgent', 'original_repair_job_id' => $original->id, 'customer_id' => $original->customer_id, 'device_id' => $original->device_id]);

    $html = ($this->print)($this->s->cashierA, $claim)->getContent();

    expect($html)->toContain('URGENT')->toContain('Warranty claim of')->toContain($original->tracking_number);
});
