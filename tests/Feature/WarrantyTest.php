<?php

use App\Models\Customer;
use App\Models\Device;
use App\Models\RepairJob;
use App\Models\RepairLabor;
use App\Models\RepairStatusHistory;
use App\Models\RepairWarranty;
use App\Models\Service;
use App\Services\SettingsService;
use App\Services\WarrantyService;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->s = scenario();
    $this->s->organization->update(['timezone' => 'UTC']);
    $this->ready = fn (array $o = []) => RepairJob::factory()->create([
        'branch_id' => $this->s->a->id, 'technician_id' => $this->s->technicianA->id,
        'status_code' => 'ready_for_pickup', 'estimated_cost' => '0.00', 'balance' => '0.00', 'warranty_days' => 30, ...$o,
    ]);
    $this->release = fn ($user, RepairJob $job, array $extra = []) => $this->actingAs($user)->patch(
        route('repairs.status', $job),
        ['status' => 'released', 'from' => 'ready_for_pickup', 'confirm_name' => $job->customer->full_name, ...$extra],
    );
    $this->issue = fn (RepairJob $job, int $days = 30) => app(WarrantyService::class)->issue($job, $days);
    $this->lookup = fn ($user, string $q) => $this->actingAs($user)->get(route('warranties.index', ['q' => $q]));
});

// Creation on release

it('creates a warranty when a job is released, using the default period and texts', function () {
    $job = ($this->ready)();

    ($this->release)($this->s->cashierA, $job)->assertSessionHasNoErrors();

    $w = RepairWarranty::firstOrFail();
    expect($w->repair_job_id)->toBe($job->id)->and($w->device_id)->toBe($job->device_id)
        ->and($w->status)->toBe('active')->and($w->organization_id)->toBe($this->s->organization->id)
        ->and($w->start_date->toDateString())->toBe(now('UTC')->toDateString())
        ->and($w->end_date->toDateString())->toBe(now('UTC')->addDays(30)->toDateString())
        ->and($w->coverage)->not->toBe('')->and($w->conditions)->not->toBeNull();
});

it('uses the warranty texts from settings', function () {
    $this->actingAs($this->s->owner)->post(route('admin.settings.update', 'operations'), [
        'operating_hours' => app(SettingsService::class)->get($this->s->organization, 'operations.operating_hours'),
        'default_warranty_days' => 45, 'warranty_reminder_days' => 7, 'warranty_coverage' => 'Parts and labor', 'warranty_conditions' => 'No water damage',
    ])->assertSessionHasNoErrors();
    $job = ($this->ready)(['warranty_days' => 45]);

    ($this->release)($this->s->managerA, $job);

    $w = RepairWarranty::firstOrFail();
    expect($w->coverage)->toBe('Parts and labor')->and($w->conditions)->toBe('No water damage')
        ->and($w->end_date->toDateString())->toBe(now('UTC')->addDays(45)->toDateString());
});

it('lets a service warranty beat the default period', function () {
    $job = ($this->ready)();
    $short = Service::factory()->create(['organization_id' => $this->s->organization->id, 'warranty_days' => 7]);
    $long = Service::factory()->create(['organization_id' => $this->s->organization->id, 'warranty_days' => 90]);
    foreach ([$short, $long] as $service) {
        (new RepairLabor(['branch_id' => $job->branch_id, 'repair_job_id' => $job->id, 'service_id' => $service->id, 'description' => 'x', 'amount' => '0.00', 'kind' => 'labor']))
            ->forceFill(['organization_id' => $job->organization_id])->save();
    }

    ($this->release)($this->s->managerA, $job);

    expect(RepairWarranty::firstOrFail()->end_date->toDateString())->toBe(now('UTC')->addDays(90)->toDateString());
});

it('creates no warranty when the period is zero', function () {
    ($this->release)($this->s->cashierA, ($this->ready)(['warranty_days' => 0]));
    expect(RepairWarranty::count())->toBe(0);

    $job = ($this->ready)();
    $none = Service::factory()->create(['organization_id' => $this->s->organization->id, 'warranty_days' => 0]);
    (new RepairLabor(['branch_id' => $job->branch_id, 'repair_job_id' => $job->id, 'service_id' => $none->id, 'description' => 'x', 'amount' => '0.00', 'kind' => 'labor']))
        ->forceFill(['organization_id' => $job->organization_id])->save();
    ($this->release)($this->s->cashierA, $job);
    expect(RepairWarranty::count())->toBe(0);
});

it('lets only warranties.manage users set the days on release', function () {
    ($this->release)($this->s->cashierA, ($this->ready)(), ['warranty_days' => 365]);
    expect(RepairWarranty::firstOrFail()->end_date->toDateString())->toBe(now('UTC')->addDays(30)->toDateString());

    RepairWarranty::query()->delete();
    ($this->release)($this->s->managerA, ($this->ready)(), ['warranty_days' => 60]);
    expect(RepairWarranty::firstOrFail()->end_date->toDateString())->toBe(now('UTC')->addDays(60)->toDateString());

    RepairWarranty::query()->delete();
    ($this->release)($this->s->managerA, ($this->ready)(), ['warranty_days' => 0]);
    expect(RepairWarranty::count())->toBe(0);
});

it('does not create a warranty for other status changes or a blocked release', function () {
    $job = ($this->ready)(['balance' => '100.00']);
    ($this->release)($this->s->cashierA, $job)->assertSessionHasErrors('status');
    expect(RepairWarranty::count())->toBe(0);
});

// States

it('derives covered, expired and voided states from the end date', function () {
    $service = app(WarrantyService::class);
    $today = now('UTC')->toDateString();
    $w = ($this->issue)(($this->ready)(), 10);

    expect($service->state($w, $today))->toBe(['state' => 'covered', 'days_remaining' => 10]);
    expect($service->state($w, $w->end_date->toDateString()))->toBe(['state' => 'covered', 'days_remaining' => 0]);
    expect($service->state($w, $w->end_date->copy()->addDay()->toDateString()))->toBe(['state' => 'expired', 'days_remaining' => null]);

    $w->forceFill(['status' => 'voided'])->save();
    expect($service->state($w, $today))->toBe(['state' => 'voided', 'days_remaining' => null]);
});

// Lookup

it('finds a warranty by tracking number, IMEI, serial number and phone', function () {
    $customer = Customer::factory()->create(['organization_id' => $this->s->organization->id, 'phone_normalized' => '09175551234']);
    $device = Device::factory()->create(['customer_id' => $customer->id, 'imei' => '356789012345678', 'serial_number' => 'SN-998877']);
    $job = ($this->ready)(['customer_id' => $customer->id, 'device_id' => $device->id, 'tracking_number' => 'AAA-RJ-261201-0007']);
    ($this->issue)($job);

    foreach (['AAA-RJ-261201-0007', '356789012345678', 'SN-998877', '0917 555 1234', '+63 917 555 1234'] as $term) {
        ($this->lookup)($this->s->cashierA, $term)->assertInertia(fn (Assert $p) => $p
            ->has('results', 1)->where('results.0.job.tracking_number', 'AAA-RJ-261201-0007')->where('results.0.state', 'covered'));
    }
});

it('reports nothing for unknown terms and ignores very short ones', function () {
    ($this->issue)(($this->ready)());

    ($this->lookup)($this->s->cashierA, 'ZZZ-unknown')->assertInertia(fn (Assert $p) => $p->where('searched', true)->has('results', 0));
    ($this->lookup)($this->s->cashierA, 'ab')->assertInertia(fn (Assert $p) => $p->where('searched', false)->has('results', 0));
    expect(DB::table('audit_logs')->where('event', 'warranty.lookup')->count())->toBe(1);
});

it('records each lookup without keeping the full phone number or IMEI', function () {
    $customer = Customer::factory()->create(['organization_id' => $this->s->organization->id, 'phone_normalized' => '09175551234']);
    $device = Device::factory()->create(['customer_id' => $customer->id, 'imei' => '356789012345678']);
    ($this->issue)(($this->ready)(['customer_id' => $customer->id, 'device_id' => $device->id]));

    ($this->lookup)($this->s->cashierA, '356789012345678');
    ($this->lookup)($this->s->cashierA, '09175551234');

    $rows = DB::table('audit_logs')->where('event', 'warranty.lookup')->get();
    expect($rows)->toHaveCount(2);
    foreach ($rows as $row) {
        expect($row->user_id)->toBe($this->s->cashierA->id)->and($row->new_values)->not->toContain('356789012345678')->not->toContain('09175551234')
            ->and((int) json_decode($row->new_values, true)['found'])->toBe(1);
    }
    expect(json_decode($rows[0]->new_values, true)['query'])->toBe('•••5678');
});

it('keeps lookups inside the user\'s branches and organization', function () {
    $other = RepairJob::factory()->create(['branch_id' => $this->s->b->id, 'tracking_number' => 'BBB-RJ-261201-0001']);
    ($this->issue)($other);
    $foreign = RepairJob::factory()->create(['tracking_number' => 'ZZZ-RJ-261201-0001']);
    ($this->issue)($foreign);

    ($this->lookup)($this->s->cashierA, 'BBB-RJ-261201-0001')->assertInertia(fn (Assert $p) => $p->has('results', 0));
    ($this->lookup)($this->s->cashierB, 'BBB-RJ-261201-0001')->assertInertia(fn (Assert $p) => $p->has('results', 1));
    ($this->lookup)($this->s->owner, 'BBB-RJ-261201-0001')->assertInertia(fn (Assert $p) => $p->has('results', 1));
    ($this->lookup)($this->s->owner, 'ZZZ-RJ-261201-0001')->assertInertia(fn (Assert $p) => $p->has('results', 0));
});

it('requires the lookup permission', function () {
    $this->actingAs($this->s->inventoryA)->get(route('warranties.index'))->assertForbidden();
    $this->actingAs($this->s->technicianA)->get(route('warranties.index'))->assertOk();
});

// Claims

it('opens a claim job linked to the original with no charge and no new warranty', function () {
    $original = ($this->ready)();
    $w = ($this->issue)($original);

    $this->actingAs($this->s->cashierA)->post(route('warranties.claim', $w), ['branch_id' => $this->s->a->id, 'reported_problem' => 'Touch stopped again'])
        ->assertSessionHasNoErrors();

    $claim = RepairJob::where('original_repair_job_id', $original->id)->firstOrFail();
    expect($claim->customer_id)->toBe($original->customer_id)->and($claim->device_id)->toBe($original->device_id)
        ->and($claim->status_code)->toBe('received')->and($claim->estimated_cost)->toBe('0.00')->and($claim->balance)->toBe('0.00')
        ->and($claim->warranty_days)->toBe(0)->and($claim->reported_problem)->toBe('Touch stopped again')
        ->and(RepairStatusHistory::where('repair_job_id', $claim->id)->value('remarks'))->toBe('Warranty claim');

    // Releasing the claim job creates no new warranty.
    $claim->forceFill(['status_code' => 'ready_for_pickup'])->save();
    ($this->release)($this->s->cashierA, $claim)->assertSessionHasNoErrors();
    expect(RepairWarranty::count())->toBe(1);
});

it('allows one open claim at a time and a new one after it closes', function () {
    $w = ($this->issue)(($this->ready)());
    $claim = fn () => $this->actingAs($this->s->cashierA)->post(route('warranties.claim', $w), ['branch_id' => $this->s->a->id, 'reported_problem' => 'Again']);

    $claim()->assertSessionHasNoErrors();
    $claim()->assertSessionHasErrors('warranty');
    expect(RepairJob::whereNotNull('original_repair_job_id')->count())->toBe(1);

    RepairJob::whereNotNull('original_repair_job_id')->update(['status_code' => 'cancelled']);
    $claim()->assertSessionHasNoErrors();
    expect(RepairJob::whereNotNull('original_repair_job_id')->count())->toBe(2);
});

it('refuses claims on expired and voided warranties', function () {
    $expired = ($this->issue)(($this->ready)());
    $expired->forceFill(['end_date' => now('UTC')->subDay()->toDateString()])->save();
    $voided = ($this->issue)(($this->ready)());
    $voided->forceFill(['status' => 'voided'])->save();

    foreach ([$expired, $voided] as $w) {
        $this->actingAs($this->s->cashierA)->post(route('warranties.claim', $w), ['branch_id' => $this->s->a->id, 'reported_problem' => 'x'])->assertSessionHasErrors('warranty');
    }
    expect(RepairJob::whereNotNull('original_repair_job_id')->count())->toBe(0);
});

it('limits who can open claims and where', function () {
    $w = ($this->issue)(($this->ready)());
    $body = ['branch_id' => $this->s->a->id, 'reported_problem' => 'x'];

    $this->actingAs($this->s->technicianA)->post(route('warranties.claim', $w), $body)->assertForbidden();
    $this->actingAs($this->s->cashierA)->post(route('warranties.claim', $w), ['branch_id' => $this->s->b->id, 'reported_problem' => 'x'])->assertNotFound();
    $this->actingAs($this->s->cashierA)->post(route('warranties.claim', $w), ['reported_problem' => ''])->assertSessionHasErrors(['branch_id', 'reported_problem']);

    $foreign = ($this->issue)(RepairJob::factory()->create(['branch_id' => $this->s->b->id]));
    $this->actingAs($this->s->cashierA)->post(route('warranties.claim', $foreign), $body)->assertNotFound();
    expect(RepairJob::whereNotNull('original_repair_job_id')->count())->toBe(0);
});

it('marks claim availability in the lookup results', function () {
    $w = ($this->issue)(($this->ready)(['tracking_number' => 'AAA-RJ-261201-0042']));

    ($this->lookup)($this->s->cashierA, 'AAA-RJ-261201-0042')->assertInertia(fn (Assert $p) => $p->where('results.0.can_claim', true)->where('results.0.open_claim', false));
    ($this->lookup)($this->s->technicianA, 'AAA-RJ-261201-0042')->assertInertia(fn (Assert $p) => $p->where('results.0.can_claim', false));

    $this->actingAs($this->s->cashierA)->post(route('warranties.claim', $w), ['branch_id' => $this->s->a->id, 'reported_problem' => 'x']);
    ($this->lookup)($this->s->cashierA, 'AAA-RJ-261201-0042')->assertInertia(fn (Assert $p) => $p->where('results.0.can_claim', false)->where('results.0.open_claim', true));
});

// Void and extend

it('voids a warranty with a reason and records it', function () {
    $w = ($this->issue)(($this->ready)());

    $this->actingAs($this->s->managerA)->post(route('warranties.invalidate', $w), ['reason' => ''])->assertSessionHasErrors('reason');
    $this->actingAs($this->s->managerA)->post(route('warranties.invalidate', $w), ['reason' => 'Water damage found'])->assertSessionHasNoErrors();

    expect($w->fresh()->status)->toBe('voided')->and($w->fresh()->voided_reason)->toBe('Water damage found');
    $this->assertDatabaseHas('audit_logs', ['event' => 'warranty.voided', 'reason' => 'Water damage found', 'user_id' => $this->s->managerA->id]);
    $this->actingAs($this->s->managerA)->post(route('warranties.invalidate', $w), ['reason' => 'again'])->assertSessionHasErrors('reason');
});

it('extends a warranty with a reason and blocks extending a void one', function () {
    $w = ($this->issue)(($this->ready)(), 10);
    $end = $w->end_date->copy();

    $this->actingAs($this->s->managerA)->post(route('warranties.extend', $w), ['days' => 0, 'reason' => 'x'])->assertSessionHasErrors('days');
    $this->actingAs($this->s->managerA)->post(route('warranties.extend', $w), ['days' => 15])->assertSessionHasErrors('reason');
    $this->actingAs($this->s->managerA)->post(route('warranties.extend', $w), ['days' => 15, 'reason' => 'Goodwill'])->assertSessionHasNoErrors();

    expect($w->fresh()->end_date->toDateString())->toBe($end->addDays(15)->toDateString());
    $this->assertDatabaseHas('audit_logs', ['event' => 'warranty.extended', 'reason' => 'Goodwill']);

    $w->forceFill(['status' => 'voided'])->save();
    $this->actingAs($this->s->managerA)->post(route('warranties.extend', $w), ['days' => 5, 'reason' => 'x'])->assertSessionHasErrors('days');
});

it('limits void and extend to warranties.manage and to visible branches', function () {
    $w = ($this->issue)(($this->ready)());

    foreach (['warranties.invalidate' => ['reason' => 'x'], 'warranties.extend' => ['days' => 5, 'reason' => 'x']] as $route => $body) {
        $this->actingAs($this->s->cashierA)->post(route($route, $w), $body)->assertForbidden();
        $this->actingAs($this->s->technicianA)->post(route($route, $w), $body)->assertForbidden();
        $this->actingAs($this->s->managerB)->post(route($route, $w), $body)->assertNotFound();
    }
    expect($w->fresh()->status)->toBe('active');
});

it('shows the warranty and claim link on the job page', function () {
    $original = ($this->ready)();
    $w = ($this->issue)($original);
    $this->actingAs($this->s->cashierA)->post(route('warranties.claim', $w), ['branch_id' => $this->s->a->id, 'reported_problem' => 'x']);
    $claim = RepairJob::where('original_repair_job_id', $original->id)->firstOrFail();

    $this->actingAs($this->s->cashierA)->get(route('repairs.show', $original))
        ->assertInertia(fn (Assert $p) => $p->where('warranty.state', 'covered')->where('claim_of', null)->where('release.warranty_days', 30));
    $this->actingAs($this->s->cashierA)->get(route('repairs.show', $claim))
        ->assertInertia(fn (Assert $p) => $p->where('warranty', null)->where('claim_of.tracking_number', $original->tracking_number));
});
