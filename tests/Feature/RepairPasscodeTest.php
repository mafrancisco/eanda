<?php

use App\Models\RepairJob;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->s = scenario();
    $this->job = fn (array $o = []) => RepairJob::factory()->create([
        'branch_id' => $this->s->a->id, 'technician_id' => $this->s->technicianA->id,
        'status_code' => 'in_progress', 'device_passcode' => 'P@ss-4821', ...$o,
    ]);
    $this->reveal = fn ($user, RepairJob $job) => $this->actingAs($user)->postJson(route('repairs.passcode.reveal', $job));
});

it('reveals the passcode to the assigned technician and writes an audit entry', function () {
    $job = ($this->job)();

    ($this->reveal)($this->s->technicianA, $job)
        ->assertOk()
        ->assertExactJson(['passcode' => 'P@ss-4821'])
        ->assertHeader('Cache-Control', 'no-store, private');

    $this->assertDatabaseHas('audit_logs', [
        'event' => 'repair_job.passcode_revealed', 'user_id' => $this->s->technicianA->id,
        'auditable_id' => $job->id, 'branch_id' => $this->s->a->id,
    ]);
});

it('audits every reveal separately and never stores the passcode in the trail', function () {
    $job = ($this->job)();

    ($this->reveal)($this->s->managerA, $job)->assertOk();
    ($this->reveal)($this->s->managerA, $job)->assertOk();
    ($this->reveal)($this->s->owner, $job)->assertOk();

    expect(DB::table('audit_logs')->where('event', 'repair_job.passcode_revealed')->count())->toBe(3);
    // Check the content columns. Hash columns are random hex and could contain any digits by chance.
    foreach (DB::table('audit_logs')->get(['event', 'old_values', 'new_values', 'reason']) as $row) {
        expect(json_encode($row))->not->toContain('P@ss-4821')->not->toContain('P@ss');
    }
    // The audit chain stays valid.
    $this->artisan('audit:verify')->assertSuccessful();
});

it('refuses users without the permission and writes no audit entry', function () {
    $job = ($this->job)();

    ($this->reveal)($this->s->cashierA, $job)->assertForbidden();
    ($this->reveal)($this->s->inventoryA, $job)->assertForbidden();

    expect(DB::table('audit_logs')->where('event', 'repair_job.passcode_revealed')->count())->toBe(0);
});

it('hides jobs from technicians who are not assigned and from other branches', function () {
    $unassigned = ($this->job)(['technician_id' => null]);
    $foreign = RepairJob::factory()->create(['branch_id' => $this->s->b->id, 'device_passcode' => '0000']);
    $otherTech = User::factory()->forBranch($this->s->a, 'Technician')->create();

    ($this->reveal)($this->s->technicianA, $unassigned)->assertNotFound();
    ($this->reveal)($otherTech, ($this->job)())->assertNotFound();
    ($this->reveal)($this->s->managerA, $foreign)->assertNotFound();
    ($this->reveal)($this->s->owner, RepairJob::factory()->create(['device_passcode' => '1'])->fresh())->assertNotFound();

    expect(DB::table('audit_logs')->where('event', 'repair_job.passcode_revealed')->count())->toBe(0);
});

it('returns not found when the job has no passcode or it was cleared', function () {
    ($this->reveal)($this->s->managerA, ($this->job)(['device_passcode' => null]))->assertNotFound();

    $job = ($this->job)(['status_code' => 'for_diagnosis']);
    $this->actingAs($this->s->managerA)->patch(route('repairs.status', $job), ['status' => 'cancelled', 'from' => 'for_diagnosis', 'remarks' => 'Customer withdrew']);
    ($this->reveal)($this->s->managerA, $job)->assertNotFound();
});

it('requires login and rejects GET', function () {
    $job = ($this->job)();

    $this->postJson(route('repairs.passcode.reveal', $job))->assertUnauthorized();
    $this->actingAs($this->s->managerA)->get('/repairs/'.$job->id.'/passcode')->assertStatus(405);
});

it('throttles repeated reveals', function () {
    $job = ($this->job)();

    foreach (range(1, 10) as $i) {
        ($this->reveal)($this->s->managerA, $job)->assertOk();
    }
    ($this->reveal)($this->s->managerA, $job)->assertStatus(429);
    expect(DB::table('audit_logs')->where('event', 'repair_job.passcode_revealed')->count())->toBe(10);
});

it('never puts the passcode in the job page and only offers the reveal to permitted users', function () {
    $job = ($this->job)();

    foreach ([$this->s->managerA, $this->s->technicianA, $this->s->cashierA, $this->s->owner] as $user) {
        $response = $this->actingAs($user)->get(route('repairs.show', $job));
        expect($response->getContent())->not->toContain('P@ss-4821');
    }

    $this->actingAs($this->s->technicianA)->get(route('repairs.show', $job))
        ->assertInertia(fn (Assert $p) => $p->where('job.has_passcode', true)->where('can.viewPasscode', true));
    $this->actingAs($this->s->cashierA)->get(route('repairs.show', $job))
        ->assertInertia(fn (Assert $p) => $p->where('job.has_passcode', true)->where('can.viewPasscode', false));
    $this->actingAs($this->s->managerA)->get(route('repairs.show', ($this->job)(['device_passcode' => null])))
        ->assertInertia(fn (Assert $p) => $p->where('job.has_passcode', false)->where('can.viewPasscode', false));
});
