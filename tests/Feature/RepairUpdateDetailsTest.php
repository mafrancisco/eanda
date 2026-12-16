<?php

use App\Models\AuditLog;
use App\Models\RepairJob;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    $this->s = scenario();
    $this->job = fn (array $o = []) => RepairJob::factory()->create(['branch_id' => $this->s->a->id, 'status_code' => 'received', ...$o]);
    $this->edit = fn ($user, RepairJob $job, array $changes = []) => $this->actingAs($user)->patch(route('repairs.update', $job), [
        'reported_problem' => $job->reported_problem, 'priority' => $job->priority, ...$changes,
    ]);
});

it('updates job and device details and records old and new values in the audit trail', function () {
    $job = ($this->job)(['reported_problem' => 'Cracked screen', 'priority' => 'normal']);
    $job->device->forceFill(['imei' => '356789012345678'])->save();

    ($this->edit)($this->s->managerA, $job, [
        'reported_problem' => 'Cracked screen and no charging', 'priority' => 'urgent',
        'imei' => '356789012345679', 'estimated_completion_at' => now()->addDays(3)->toDateString(),
    ])->assertSessionHasNoErrors();

    $job->refresh();
    expect($job->reported_problem)->toBe('Cracked screen and no charging')
        ->and($job->priority)->toBe('urgent')
        ->and($job->estimated_completion_at->toDateString())->toBe(now()->addDays(3)->toDateString())
        ->and($job->device->imei)->toBe('356789012345679');

    $log = AuditLog::query()->where('event', 'repair_job.details_updated')->where('auditable_id', $job->id)->firstOrFail();
    expect($log->user_id)->toBe($this->s->managerA->id)
        ->and($log->old_values)->toMatchArray(['reported_problem' => 'Cracked screen', 'priority' => 'normal', 'device.imei' => '356789012345678'])
        ->and($log->new_values)->toMatchArray(['priority' => 'urgent', 'device.imei' => '356789012345679']);
});

it('does not log or change anything when nothing differs', function () {
    $job = ($this->job)();

    ($this->edit)($this->s->managerA, $job)->assertSessionHasNoErrors();

    $this->assertDatabaseMissing('audit_logs', ['event' => 'repair_job.details_updated']);
});

it('never changes money, status, technician or passcode through this endpoint', function () {
    $job = ($this->job)(['estimated_cost' => '500.00', 'technician_id' => $this->s->technicianA->id]);

    ($this->edit)($this->s->managerA, $job, ['estimated_cost' => '1.00', 'status_code' => 'released', 'technician_id' => null, 'device_passcode' => '0000', 'balance' => '0.00']);

    $fresh = $job->fresh();
    expect($fresh->estimated_cost)->toBe('500.00')
        ->and($fresh->status_code)->toBe('received')
        ->and($fresh->technician_id)->toBe($this->s->technicianA->id)
        ->and($fresh->device_passcode)->toBe($job->device_passcode);
});

it('lets a cashier edit only before diagnosis starts', function () {
    $received = ($this->job)();
    $diagnosing = ($this->job)(['status_code' => 'for_diagnosis']);

    ($this->edit)($this->s->cashierA, $received, ['priority' => 'urgent'])->assertSessionHasNoErrors();
    expect($received->fresh()->priority)->toBe('urgent');

    ($this->edit)($this->s->cashierA, $diagnosing, ['priority' => 'urgent'])->assertForbidden();
    expect($diagnosing->fresh()->priority)->not->toBe('urgent');
});

it('lets a technician edit only their own open jobs', function () {
    $own = ($this->job)(['technician_id' => $this->s->technicianA->id, 'status_code' => 'in_progress']);
    $other = ($this->job)(['status_code' => 'in_progress']);

    ($this->edit)($this->s->technicianA, $own, ['device_condition' => 'Back glass cracked'])->assertSessionHasNoErrors();
    expect($own->fresh()->device_condition)->toBe('Back glass cracked');

    ($this->edit)($this->s->technicianA, $other, ['device_condition' => 'x'])->assertNotFound();
});

it('refuses closed jobs and roles without the permission', function () {
    $released = ($this->job)(['status_code' => 'released']);
    $open = ($this->job)();

    ($this->edit)($this->s->owner, $released, ['priority' => 'urgent'])->assertForbidden();
    ($this->edit)($this->s->inventoryA, $open, ['priority' => 'urgent'])->assertForbidden();
});

it('hides jobs from another branch', function () {
    $foreign = RepairJob::factory()->create(['branch_id' => $this->s->b->id, 'status_code' => 'received']);

    ($this->edit)($this->s->managerA, $foreign, ['priority' => 'urgent'])->assertNotFound();
    expect($foreign->fresh()->priority)->not->toBe('urgent');
});

it('validates the edited fields', function () {
    $job = ($this->job)();

    ($this->edit)($this->s->managerA, $job, ['reported_problem' => '', 'priority' => 'whenever', 'imei' => '123', 'estimated_completion_at' => '2001-01-01'])
        ->assertSessionHasErrors(['reported_problem', 'priority', 'imei', 'estimated_completion_at']);
});

it('keeps a due date that is already in the past when it is not changed', function () {
    $job = ($this->job)(['estimated_completion_at' => now()->subDays(2)]);

    ($this->edit)($this->s->managerA, $job, ['estimated_completion_at' => now()->subDays(2)->toDateString(), 'priority' => 'urgent'])
        ->assertSessionHasNoErrors();
    expect($job->fresh()->priority)->toBe('urgent');
});

it('offers the edit form only to users who may edit the job', function () {
    $job = ($this->job)();

    $this->actingAs($this->s->managerA)->get(route('repairs.show', $job))->assertInertia(fn ($page) => $page->where('can.update', true));
    $this->actingAs($this->s->cashierA)->get(route('repairs.show', ($this->job)(['status_code' => 'in_progress'])))->assertInertia(fn ($page) => $page->where('can.update', false));
});

it('grants repairs.update to the intended default roles only', function () {
    expect(Permission::where('name', 'repairs.update')->exists())->toBeTrue();

    foreach (['managerA', 'cashierA', 'technicianA', 'owner', 'superAdmin'] as $who) {
        expect($this->s->$who->can('repairs.update'))->toBeTrue("{$who} should be able to edit");
    }
    expect($this->s->inventoryA->can('repairs.update'))->toBeFalse();
});
