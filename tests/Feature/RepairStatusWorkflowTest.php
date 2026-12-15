<?php

use App\Enums\RepairStatus;
use App\Models\Product;
use App\Models\RepairDiagnosis;
use App\Models\RepairJob;
use App\Models\RepairStatusHistory;
use Illuminate\Database\QueryException;
use Inertia\Testing\AssertableInertia as Assert;

function withDiagnosis(RepairJob $job, int $technicianId): RepairJob
{
    (new RepairDiagnosis([
        'branch_id' => $job->branch_id, 'repair_job_id' => $job->id, 'technician_id' => $technicianId, 'diagnosis' => 'Bad display flex',
    ]))->forceFill(['organization_id' => $job->organization_id])->save();

    return $job;
}

beforeEach(function () {
    $this->s = scenario();
    $this->job = fn (array $o = []) => RepairJob::factory()->create([
        'branch_id' => $this->s->a->id, 'received_by' => $this->s->cashierA->id,
        'technician_id' => $this->s->technicianA->id, ...$o,
    ]);
    $this->move = fn ($user, RepairJob $job, string $to, array $extra = []) => $this->actingAs($user)->patch(
        route('repairs.status', $job),
        ['status' => $to, 'from' => $job->fresh()->status_code, ...$extra],
    );
});

it('defines the documented transition map', function () {
    $map = collect(RepairStatus::cases())->mapWithKeys(fn ($s) => [$s->value => array_map(fn ($n) => $n->value, $s->next())])->all();

    expect($map['received'])->toBe(['for_diagnosis', 'cancelled'])
        ->and($map['for_diagnosis'])->toBe(['awaiting_approval', 'unrepairable', 'cancelled'])
        ->and($map['awaiting_approval'])->toBe(['in_progress', 'cancelled'])
        ->and($map['in_progress'])->toBe(['awaiting_parts', 'for_quality_testing', 'cancelled'])
        ->and($map['awaiting_parts'])->toBe(['in_progress', 'cancelled'])
        ->and($map['for_quality_testing'])->toBe(['ready_for_pickup', 'in_progress', 'cancelled'])
        ->and($map['ready_for_pickup'])->toBe(['released', 'cancelled'])
        ->and($map['released'])->toBe([])->and($map['unrepairable'])->toBe([])->and($map['cancelled'])->toBe([]);
});

it('walks a job through the whole workflow and records every step', function () {
    $job = ($this->job)();
    $steps = [
        [$this->s->cashierA, 'for_diagnosis', []],
        [$this->s->technicianA, 'awaiting_approval', []],
        [$this->s->managerA, 'in_progress', ['remarks' => 'Customer approved by phone']],
        [$this->s->technicianA, 'awaiting_parts', []],
        [$this->s->technicianA, 'in_progress', []],
        [$this->s->technicianA, 'for_quality_testing', []],
        [$this->s->technicianA, 'ready_for_pickup', []],
    ];

    foreach ($steps as [$user, $to, $extra]) {
        if ($to === 'awaiting_approval') {
            withDiagnosis($job, $this->s->technicianA->id);
        }
        ($this->move)($user, $job, $to, $extra)->assertSessionHasNoErrors();
        expect($job->fresh()->status_code)->toBe($to);
    }

    expect($job->fresh()->completed_at)->not->toBeNull();

    $history = RepairStatusHistory::where('repair_job_id', $job->id)->orderBy('id')->get();
    expect($history->pluck('new_status')->all())->toBe(['for_diagnosis', 'awaiting_approval', 'in_progress', 'awaiting_parts', 'in_progress', 'for_quality_testing', 'ready_for_pickup'])
        ->and($history[0]->previous_status)->toBe('received')
        ->and($history[2]->remarks)->toBe('Customer approved by phone')
        ->and($history[2]->changed_by)->toBe($this->s->managerA->id);
});

it('rejects transitions outside the map', function () {
    $job = ($this->job)();

    ($this->move)($this->s->owner, $job, 'ready_for_pickup')->assertSessionHasErrors('status');
    ($this->move)($this->s->owner, $job, 'released')->assertSessionHasErrors('status');
    expect($job->fresh()->status_code)->toBe('received');

    foreach (['released', 'cancelled', 'unrepairable'] as $terminal) {
        $done = ($this->job)(['status_code' => $terminal]);
        ($this->move)($this->s->owner, $done, 'in_progress')->assertSessionHasErrors('status');
        ($this->move)($this->s->owner, $done, 'received')->assertSessionHasErrors('status');
    }
});

it('requires a reason for cancelling, unrepairable and failed quality tests', function () {
    $job = ($this->job)(['status_code' => 'for_diagnosis']);
    ($this->move)($this->s->managerA, $job, 'unrepairable')->assertSessionHasErrors('remarks');
    ($this->move)($this->s->managerA, $job, 'unrepairable', ['remarks' => 'Board damage'])->assertSessionHasNoErrors();

    $job2 = ($this->job)(['status_code' => 'for_quality_testing']);
    ($this->move)($this->s->technicianA, $job2, 'in_progress')->assertSessionHasErrors('remarks');
    ($this->move)($this->s->technicianA, $job2, 'in_progress', ['remarks' => 'Touch still failing'])->assertSessionHasNoErrors();

    $job3 = ($this->job)();
    ($this->move)($this->s->cashierA, $job3, 'cancelled', ['remarks' => '   '])->assertSessionHasErrors('remarks');
    ($this->move)($this->s->cashierA, $job3, 'cancelled', ['remarks' => 'Customer changed mind'])->assertSessionHasNoErrors();
    expect($job3->fresh()->status_code)->toBe('cancelled');
});

it('limits cashiers to sending to diagnosis, releasing and cancelling before work starts', function () {
    $received = ($this->job)();
    ($this->move)($this->s->cashierA, $received, 'for_diagnosis')->assertSessionHasNoErrors();

    $diagnosis = ($this->job)(['status_code' => 'for_diagnosis']);
    ($this->move)($this->s->cashierA, $diagnosis, 'awaiting_approval')->assertForbidden();

    $started = ($this->job)(['status_code' => 'in_progress']);
    ($this->move)($this->s->cashierA, $started, 'cancelled', ['remarks' => 'x'])->assertForbidden();
    ($this->move)($this->s->managerA, $started, 'cancelled', ['remarks' => 'Customer withdrew'])->assertSessionHasNoErrors();
});

it('limits technicians to their own jobs and to work statuses', function () {
    $mine = withDiagnosis(($this->job)(['status_code' => 'for_diagnosis']), $this->s->technicianA->id);
    $theirs = ($this->job)(['status_code' => 'for_diagnosis', 'technician_id' => null]);

    ($this->move)($this->s->technicianA, $mine, 'awaiting_approval')->assertSessionHasNoErrors();
    ($this->move)($this->s->technicianA, $theirs, 'awaiting_approval')->assertNotFound();

    $received = ($this->job)();
    ($this->move)($this->s->technicianA, $received, 'for_diagnosis')->assertForbidden();
    ($this->move)($this->s->technicianA, $received, 'cancelled', ['remarks' => 'x'])->assertForbidden();

    $ready = ($this->job)(['status_code' => 'ready_for_pickup', 'balance' => '0.00']);
    ($this->move)($this->s->technicianA, $ready, 'released', ['confirm_name' => $ready->customer->full_name])->assertForbidden();
});

it('lists only the transitions the user may make', function () {
    $job = ($this->job)(['status_code' => 'for_diagnosis']);

    $codes = fn ($user) => collect($this->actingAs($user)->get(route('repairs.show', $job))->viewData('page')['props']['transitions'])->pluck('code')->all();

    expect($codes($this->s->cashierA))->toBe(['cancelled'])
        ->and($codes($this->s->technicianA))->toBe(['awaiting_approval', 'unrepairable'])
        ->and($codes($this->s->managerA))->toBe(['awaiting_approval', 'unrepairable', 'cancelled']);
});

it('rejects a stale submission when the job changed in the meantime', function () {
    $job = ($this->job)();
    $this->actingAs($this->s->managerA)->patch(route('repairs.status', $job), ['status' => 'for_diagnosis', 'from' => 'in_progress'])
        ->assertSessionHasErrors('status');
    expect($job->fresh()->status_code)->toBe('received');
});

it('releases only with the customer name and a zero balance', function () {
    $job = ($this->job)(['status_code' => 'ready_for_pickup', 'balance' => '0.00', 'device_passcode' => '1234']);

    ($this->move)($this->s->cashierA, $job, 'released')->assertSessionHasErrors('confirm_name');
    ($this->move)($this->s->cashierA, $job, 'released', ['confirm_name' => 'Wrong Person'])->assertSessionHasErrors('confirm_name');
    ($this->move)($this->s->cashierA, $job, 'released', ['confirm_name' => '  '.strtoupper($job->customer->full_name).' '])->assertSessionHasNoErrors();

    $fresh = $job->fresh();
    expect($fresh->status_code)->toBe('released')->and($fresh->released_at)->not->toBeNull()->and($fresh->device_passcode)->toBeNull();
});

it('blocks release with an unpaid balance unless a manager overrides with a reason', function () {
    $job = ($this->job)(['status_code' => 'ready_for_pickup', 'balance' => '250.00']);
    $name = $job->customer->full_name;

    ($this->move)($this->s->cashierA, $job, 'released', ['confirm_name' => $name])->assertSessionHasErrors('status');
    ($this->move)($this->s->cashierA, $job, 'released', ['confirm_name' => $name, 'override_balance' => true, 'remarks' => 'ok'])->assertSessionHasErrors('status');
    ($this->move)($this->s->managerA, $job, 'released', ['confirm_name' => $name, 'override_balance' => true])->assertSessionHasErrors('remarks');
    expect($job->fresh()->status_code)->toBe('ready_for_pickup');

    ($this->move)($this->s->managerA, $job, 'released', ['confirm_name' => $name, 'override_balance' => true, 'remarks' => 'Owner approved credit'])->assertSessionHasNoErrors();
    expect($job->fresh()->status_code)->toBe('released');

    $this->assertDatabaseHas('audit_logs', ['event' => 'repair_job.status_changed', 'reason' => 'Owner approved credit', 'user_id' => $this->s->managerA->id]);
});

it('clears the passcode when a job is cancelled and keeps it otherwise', function () {
    $job = ($this->job)(['device_passcode' => '9999']);
    ($this->move)($this->s->cashierA, $job, 'for_diagnosis');
    expect($job->fresh()->device_passcode)->toBe('9999');

    ($this->move)($this->s->managerA, $job, 'cancelled', ['remarks' => 'Customer withdrew']);
    expect($job->fresh()->device_passcode)->toBeNull();
});

it('blocks cancelling a job that has consumed parts', function () {
    $job = ($this->job)(['status_code' => 'in_progress']);
    $product = Product::factory()->create(['organization_id' => $this->s->organization->id]);
    DB::table('repair_parts')->insert([
        'organization_id' => $this->s->organization->id, 'branch_id' => $this->s->a->id, 'repair_job_id' => $job->id,
        'product_id' => $product->id, 'quantity' => 1, 'status' => 'consumed', 'recorded_by' => $this->s->technicianA->id,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    ($this->move)($this->s->managerA, $job, 'cancelled', ['remarks' => 'x'])->assertSessionHasErrors('status');
    expect($job->fresh()->status_code)->toBe('in_progress');
});

it('keeps foreign branches and organizations out of reach', function () {
    $other = RepairJob::factory()->create(['branch_id' => $this->s->b->id]);
    ($this->move)($this->s->managerA, $other, 'for_diagnosis')->assertNotFound();

    $foreign = RepairJob::factory()->create();
    ($this->move)($this->s->owner, $foreign, 'for_diagnosis')->assertNotFound();
});

it('rejects unknown status values and unauthenticated requests', function () {
    $job = ($this->job)();
    $this->actingAs($this->s->managerA)->patch(route('repairs.status', $job), ['status' => 'banana', 'from' => 'received'])->assertSessionHasErrors('status');

    auth()->logout();
    $this->patch(route('repairs.status', $job), ['status' => 'for_diagnosis', 'from' => 'received'])->assertRedirect();
});

it('appends history rows that cannot be edited afterwards', function () {
    $job = ($this->job)();
    ($this->move)($this->s->cashierA, $job, 'for_diagnosis');

    expect(fn () => DB::table('repair_status_histories')->where('repair_job_id', $job->id)->update(['remarks' => 'tampered']))
        ->toThrow(QueryException::class, 'append-only');
});

it('shows the status history on the job page', function () {
    $job = ($this->job)();
    ($this->move)($this->s->cashierA, $job, 'for_diagnosis');

    $this->actingAs($this->s->cashierA)->get(route('repairs.show', $job))
        ->assertInertia(fn (Assert $p) => $p->has('history', 1)->where('history.0.to.code', 'for_diagnosis')->where('history.0.by', $this->s->cashierA->name));
});
