<?php

use App\Models\RepairJob;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->s = scenario();
    $this->job = fn (array $o = []) => RepairJob::factory()->create(['branch_id' => $this->s->a->id, ...$o]);
    $this->assign = fn ($user, RepairJob $job, $techId) => $this->actingAs($user)->patch(route('repairs.assign', $job), ['technician_id' => $techId]);
});

it('assigns a technician and records it in the audit trail', function () {
    $job = ($this->job)();

    ($this->assign)($this->s->managerA, $job, $this->s->technicianA->id)->assertSessionHasNoErrors();

    expect($job->fresh()->technician_id)->toBe($this->s->technicianA->id);
    $this->assertDatabaseHas('audit_logs', ['event' => 'repair_job.assigned', 'user_id' => $this->s->managerA->id, 'auditable_id' => $job->id]);
});

it('reassigns and clears the technician and moves visibility with it', function () {
    $other = User::factory()->forBranch($this->s->a, 'Technician')->create();
    $job = ($this->job)(['technician_id' => $this->s->technicianA->id, 'status_code' => 'in_progress']);

    ($this->assign)($this->s->owner, $job, $other->id)->assertSessionHasNoErrors();
    expect($job->fresh()->technician_id)->toBe($other->id);
    $this->actingAs($this->s->technicianA)->get(route('repairs.show', $job))->assertNotFound();
    $this->actingAs($other)->get(route('repairs.show', $job))->assertOk();

    ($this->assign)($this->s->owner, $job, null)->assertSessionHasNoErrors();
    expect($job->fresh()->technician_id)->toBeNull();
    $this->assertDatabaseHas('audit_logs', ['event' => 'repair_job.unassigned']);
});

it('does not log an audit entry when nothing changes', function () {
    $job = ($this->job)(['technician_id' => $this->s->technicianA->id]);

    ($this->assign)($this->s->managerA, $job, $this->s->technicianA->id);

    $this->assertDatabaseMissing('audit_logs', ['event' => 'repair_job.assigned']);
});

it('only assigns active technicians of the job branch', function () {
    $job = ($this->job)();
    $inactive = User::factory()->forBranch($this->s->a, 'Technician')->create(['is_active' => false]);
    $otherBranchTech = User::factory()->forBranch($this->s->b, 'Technician')->create();

    foreach ([$this->s->cashierA->id, $inactive->id, $otherBranchTech->id, 999999] as $bad) {
        ($this->assign)($this->s->managerA, $job, $bad)->assertSessionHasErrors('technician_id');
    }
    expect($job->fresh()->technician_id)->toBeNull();
});

it('refuses assignment by users without repairs.assign', function () {
    $job = ($this->job)(['technician_id' => $this->s->technicianA->id]);

    ($this->assign)($this->s->cashierA, $job, null)->assertForbidden();
    ($this->assign)($this->s->technicianA, $job, null)->assertForbidden();
    expect($job->fresh()->technician_id)->toBe($this->s->technicianA->id);
});

it('does not reassign finished jobs and respects branch isolation', function () {
    foreach (['released', 'cancelled', 'unrepairable'] as $status) {
        ($this->assign)($this->s->managerA, ($this->job)(['status_code' => $status]), $this->s->technicianA->id)->assertSessionHasErrors('technician_id');
    }

    $foreign = RepairJob::factory()->create(['branch_id' => $this->s->b->id]);
    ($this->assign)($this->s->managerA, $foreign, $this->s->technicianA->id)->assertNotFound();
});

it('offers technicians on the job page only to users who can assign', function () {
    $job = ($this->job)(['technician_id' => $this->s->technicianA->id]);

    $this->actingAs($this->s->managerA)->get(route('repairs.show', $job))
        ->assertInertia(fn (Assert $p) => $p->where('can.assign', true)->has('technicians', 1)->where('technicians.0.value', $this->s->technicianA->id));
    $this->actingAs($this->s->technicianA)->get(route('repairs.show', $job))
        ->assertInertia(fn (Assert $p) => $p->where('can.assign', false)->has('technicians', 0));
});

it('shows technicians their open jobs grouped by status, urgent and overdue first', function () {
    $me = $this->s->technicianA;
    $urgent = ($this->job)(['technician_id' => $me->id, 'status_code' => 'in_progress', 'priority' => 'urgent']);
    $late = ($this->job)(['technician_id' => $me->id, 'status_code' => 'in_progress', 'estimated_completion_at' => now()->subDays(3)]);
    $diag = ($this->job)(['technician_id' => $me->id, 'status_code' => 'for_diagnosis', 'estimated_completion_at' => now()->addDays(3)]);
    ($this->job)(['technician_id' => $me->id, 'status_code' => 'released']);
    ($this->job)(['technician_id' => $me->id, 'status_code' => 'cancelled']);
    ($this->job)(['technician_id' => User::factory()->forBranch($this->s->a, 'Technician')->create()->id]);
    ($this->job)();

    $this->actingAs($me)->get(route('repairs.mine'))
        ->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('repairs/Mine')
            ->where('total', 3)->where('overdue', 1)
            ->has('columns', 7)
            ->where('columns', function ($columns) use ($urgent, $late, $diag) {
                $jobs = fn (string $code) => collect(collect($columns)->firstWhere('status.code', $code)['jobs']);

                return $jobs('in_progress')->pluck('id')->all() === [$urgent->id, $late->id]
                    && $jobs('for_diagnosis')->pluck('id')->all() === [$diag->id]
                    && $jobs('received')->isEmpty()
                    && $jobs('in_progress')[1]['is_overdue'] === true;
            }));
});

it('lets any job viewer open My jobs and shows an empty board when nothing is assigned', function () {
    $this->actingAs($this->s->cashierA)->get(route('repairs.mine'))
        ->assertInertia(fn (Assert $p) => $p->where('total', 0));
    $this->actingAs($this->s->inventoryA)->get(route('repairs.mine'))->assertForbidden();
});

it('filters the job list by technician, branch, priority, overdue and dates', function () {
    $mine = ($this->job)(['technician_id' => $this->s->technicianA->id, 'priority' => 'urgent', 'received_at' => now()->subDays(10), 'estimated_completion_at' => now()->subDays(2), 'status_code' => 'in_progress']);
    $unassigned = ($this->job)(['received_at' => now()->subDays(1)]);
    $branchB = RepairJob::factory()->create(['branch_id' => $this->s->b->id]);

    $ids = fn (array $query, $user = null) => collect(
        $this->actingAs($user ?? $this->s->owner)->get(route('repairs.index', $query))->viewData('page')['props']['jobs']['data'],
    )->pluck('id')->sort()->values()->all();

    expect($ids(['technician' => (string) $this->s->technicianA->id]))->toBe([$mine->id])
        ->and($ids(['technician' => 'unassigned']))->toBe(collect([$unassigned->id, $branchB->id])->sort()->values()->all())
        ->and($ids(['branch' => $this->s->b->id]))->toBe([$branchB->id])
        ->and($ids(['priority' => 'urgent']))->toBe([$mine->id])
        ->and($ids(['overdue' => '1']))->toBe([$mine->id])
        ->and($ids(['from' => now()->subDays(3)->toDateString()]))->toBe(collect([$unassigned->id, $branchB->id])->sort()->values()->all())
        ->and($ids(['to' => now()->subDays(5)->toDateString()]))->toBe([$mine->id]);
});

it('never treats finished jobs as overdue', function () {
    ($this->job)(['status_code' => 'released', 'estimated_completion_at' => now()->subDays(9)]);
    $open = ($this->job)(['status_code' => 'received', 'estimated_completion_at' => now()->subDays(9)]);

    $this->actingAs($this->s->owner)->get(route('repairs.index', ['overdue' => '1']))
        ->assertInertia(fn (Assert $p) => $p->has('jobs.data', 1)->where('jobs.data.0.id', $open->id)->where('jobs.data.0.is_overdue', true));
});

it('rejects a branch filter outside the user\'s branches and bad input', function () {
    $this->actingAs($this->s->cashierA)->get(route('repairs.index', ['branch' => $this->s->b->id]))->assertSessionHasErrors('branch');
    $this->actingAs($this->s->owner)->get(route('repairs.index', ['technician' => 'abc']))->assertSessionHasErrors('technician');
    $this->actingAs($this->s->owner)->get(route('repairs.index', ['from' => '2026-05-10', 'to' => '2026-05-01']))->assertSessionHasErrors('to');
});

it('keeps filters inside what the user may see', function () {
    ($this->job)(['technician_id' => $this->s->technicianA->id]);
    ($this->job)(['technician_id' => null]);

    $this->actingAs($this->s->technicianA)->get(route('repairs.index', ['technician' => 'unassigned']))
        ->assertInertia(fn (Assert $p) => $p->has('jobs.data', 0));
    $this->actingAs($this->s->cashierB)->get(route('repairs.index'))
        ->assertInertia(fn (Assert $p) => $p->has('jobs.data', 0));
});
