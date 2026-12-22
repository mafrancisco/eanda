<?php

use App\Models\PaymentMethod;
use App\Models\RepairDiagnosis;
use App\Models\RepairJob;
use App\Models\RepairLabor;
use App\Models\Service;
use App\Services\RepairBilling;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->s = scenario();
    $this->job = fn (array $o = []) => RepairJob::factory()->create([
        'branch_id' => $this->s->a->id, 'technician_id' => $this->s->technicianA->id,
        'status_code' => 'in_progress', 'estimated_cost' => '1000.00', 'balance' => '1000.00', ...$o,
    ]);
    // Money taken against the job, through the same service the screens use.
    $this->payJob = fn (RepairJob $job, string $amount) => app(RepairBilling::class)->takePayment(
        $this->s->managerA, $job, PaymentMethod::withoutGlobalScopes()->where('organization_id', $this->s->organization->id)->where('code', 'bank_transfer')->firstOrFail(), $amount, null, 'REF-1',
    );
    $this->diagnose = fn ($user, RepairJob $job, array $o = []) => $this->actingAs($user)->post(
        route('repairs.diagnoses.store', $job),
        ['diagnosis' => 'Cracked LCD, dead touch', ...$o],
    );
    $this->charge = fn ($user, RepairJob $job, array $o = []) => $this->actingAs($user)->post(
        route('repairs.charges.store', $job),
        ['kind' => 'labor', ...$o],
    );
    $this->service = fn (array $o = []) => Service::factory()->create(['organization_id' => $this->s->organization->id, 'standard_price' => '350.00', 'name' => 'Screen swap', ...$o]);
});

// Diagnosis

it('records a diagnosis with procedure notes and the technician who wrote it', function () {
    $job = ($this->job)(['status_code' => 'for_diagnosis']);

    ($this->diagnose)($this->s->technicianA, $job, ['procedure_notes' => 'Opened, tested flex', 'recommended_action' => 'Replace LCD'])
        ->assertSessionHasNoErrors();

    $entry = RepairDiagnosis::firstOrFail();
    expect($entry->repair_job_id)->toBe($job->id)->and($entry->technician_id)->toBe($this->s->technicianA->id)
        ->and($entry->procedure_notes)->toBe('Opened, tested flex')->and($entry->organization_id)->toBe($this->s->organization->id);
    $this->assertDatabaseHas('audit_logs', ['event' => 'repair_diagnosis.created']);
});

it('validates the diagnosis', function () {
    $job = ($this->job)();

    ($this->diagnose)($this->s->technicianA, $job, ['diagnosis' => ''])->assertSessionHasErrors('diagnosis');
    ($this->diagnose)($this->s->technicianA, $job, ['estimated_cost' => '-4'])->assertSessionHasErrors('estimated_cost');
    ($this->diagnose)($this->s->technicianA, $job, ['estimated_cost' => '12.345'])->assertSessionHasErrors('estimated_cost');
    expect(RepairDiagnosis::count())->toBe(0);
});

it('limits who can diagnose', function () {
    $job = ($this->job)();

    ($this->diagnose)($this->s->cashierA, $job)->assertForbidden();
    ($this->diagnose)($this->s->inventoryA, $job)->assertForbidden();
    ($this->diagnose)($this->s->managerA, $job)->assertSessionHasNoErrors();

    $unassigned = ($this->job)(['technician_id' => null]);
    ($this->diagnose)($this->s->technicianA, $unassigned)->assertNotFound();

    $foreign = RepairJob::factory()->create(['branch_id' => $this->s->b->id]);
    ($this->diagnose)($this->s->managerA, $foreign)->assertNotFound();
});

it('does not allow work on closed jobs', function () {
    foreach (['released', 'cancelled', 'unrepairable'] as $status) {
        $job = ($this->job)(['status_code' => $status]);
        ($this->diagnose)($this->s->managerA, $job)->assertForbidden();
        ($this->charge)($this->s->managerA, $job, ['description' => 'x', 'amount' => '10.00'])->assertForbidden();
    }
    expect(RepairDiagnosis::count())->toBe(0)->and(RepairLabor::count())->toBe(0);
});

it('replaces the job estimate when a diagnosis gives a new one', function () {
    $job = ($this->job)(['status_code' => 'for_diagnosis']);

    ($this->diagnose)($this->s->technicianA, $job, ['estimated_cost' => '1800.00']);

    $fresh = $job->fresh();
    expect($fresh->estimated_cost)->toBe('1800.00')->and($fresh->balance)->toBe('1800.00')->and($fresh->needsReapproval())->toBeFalse();
    $this->assertDatabaseHas('audit_logs', ['event' => 'repair_job.estimate_changed']);
});

it('requires a diagnosis before asking for customer approval', function () {
    $job = ($this->job)(['status_code' => 'for_diagnosis']);

    $this->actingAs($this->s->technicianA)->patch(route('repairs.status', $job), ['status' => 'awaiting_approval', 'from' => 'for_diagnosis'])
        ->assertSessionHasErrors('status');

    ($this->diagnose)($this->s->technicianA, $job);
    $this->actingAs($this->s->technicianA)->patch(route('repairs.status', $job), ['status' => 'awaiting_approval', 'from' => 'for_diagnosis'])
        ->assertSessionHasNoErrors();
});

// Customer approval

it('records the customer approval when the job moves past Awaiting Approval', function () {
    $job = ($this->job)(['status_code' => 'awaiting_approval', 'estimated_cost' => '1500.00']);
    ($this->diagnose)($this->s->technicianA, $job, ['estimated_cost' => '1500.00']);

    $this->actingAs($this->s->technicianA)->patch(route('repairs.status', $job), ['status' => 'in_progress', 'from' => 'awaiting_approval'])
        ->assertSessionHasErrors('remarks');

    $this->actingAs($this->s->technicianA)->patch(route('repairs.status', $job), ['status' => 'in_progress', 'from' => 'awaiting_approval', 'remarks' => 'Approved by phone, Mrs. Cruz'])
        ->assertSessionHasNoErrors();

    $entry = RepairDiagnosis::firstOrFail();
    expect($entry->customer_approved_at)->not->toBeNull()->and($entry->approval_note)->toBe('Approved by phone, Mrs. Cruz')
        ->and($job->fresh()->approved_estimate)->toBe('1500.00');
});

it('asks for re-approval when the estimate changes after approval and blocks finishing until then', function () {
    $job = ($this->job)(['status_code' => 'for_quality_testing', 'estimated_cost' => '1000.00', 'approved_estimate' => '1000.00']);

    ($this->diagnose)($this->s->technicianA, $job, ['estimated_cost' => '1600.00'])->assertSessionHasNoErrors();
    expect($job->fresh()->needsReapproval())->toBeTrue();
    $this->assertDatabaseHas('audit_logs', ['event' => 'repair_job.estimate_changed', 'reason' => 'Customer re-approval required']);

    $this->actingAs($this->s->technicianA)->patch(route('repairs.status', $job), ['status' => 'ready_for_pickup', 'from' => 'for_quality_testing'])
        ->assertSessionHasErrors('status');
    expect($job->fresh()->status_code)->toBe('for_quality_testing');

    $this->actingAs($this->s->technicianA)->get(route('repairs.show', $job))
        ->assertInertia(fn (Assert $p) => $p->where('needs_reapproval', true)->where('can.approveEstimate', false));

    $this->actingAs($this->s->cashierA)->post(route('repairs.approval.store', $job), ['note' => ''])->assertSessionHasErrors('note');
    $this->actingAs($this->s->cashierA)->post(route('repairs.approval.store', $job), ['note' => 'Customer agreed at counter'])->assertSessionHasNoErrors();

    $fresh = $job->fresh();
    expect($fresh->needsReapproval())->toBeFalse()->and($fresh->approved_estimate)->toBe('1600.00');
    $this->assertDatabaseHas('audit_logs', ['event' => 'repair_job.estimate_reapproved', 'reason' => 'Customer agreed at counter']);

    $this->actingAs($this->s->technicianA)->patch(route('repairs.status', $job), ['status' => 'ready_for_pickup', 'from' => 'for_quality_testing'])
        ->assertSessionHasNoErrors();
});

it('rejects a re-approval when nothing changed and from users without the permission', function () {
    $job = ($this->job)(['approved_estimate' => '1000.00']);

    $this->actingAs($this->s->cashierA)->post(route('repairs.approval.store', $job), ['note' => 'ok'])->assertSessionHasErrors('note');
    $this->actingAs($this->s->technicianA)->post(route('repairs.approval.store', $job), ['note' => 'ok'])->assertForbidden();
});

// Charges

it('adds a catalog service at its price and keeps the balance in step', function () {
    $job = ($this->job)(['estimated_cost' => '1000.00']);
    ($this->payJob)($job, '200.00');
    $service = ($this->service)();

    ($this->charge)($this->s->technicianA, $job, ['service_id' => $service->id])->assertSessionHasNoErrors();

    $line = RepairLabor::firstOrFail();
    expect($line->amount)->toBe('350.00')->and($line->description)->toBe('Screen swap')->and($line->service_id)->toBe($service->id)
        ->and($line->technician_id)->toBe($this->s->technicianA->id)->and($line->kind)->toBe('labor');
    // Charges replace the estimate as the bill: 350 - 200 down payment.
    expect($job->fresh()->balance)->toBe('150.00');
});

it('never lets the balance go below zero', function () {
    $job = ($this->job)();
    ($this->payJob)($job, '900.00');

    ($this->charge)($this->s->managerA, $job, ['description' => 'Cleaning', 'amount' => '100.00']);

    expect($job->fresh()->balance)->toBe('0.00');
});

it('blocks changing a catalog price without prices.override', function () {
    $job = ($this->job)();
    $service = ($this->service)();

    ($this->charge)($this->s->technicianA, $job, ['service_id' => $service->id, 'amount' => '100.00'])->assertSessionHasErrors('amount');
    expect(RepairLabor::count())->toBe(0);

    ($this->charge)($this->s->managerA, $job, ['service_id' => $service->id, 'amount' => '300.00'])->assertSessionHasNoErrors();
    expect(RepairLabor::firstOrFail()->amount)->toBe('300.00');
});

it('gates custom and additional charges behind repairs.custom-charges', function () {
    $job = ($this->job)();

    ($this->charge)($this->s->technicianA, $job, ['description' => 'Courier', 'amount' => '80.00'])->assertSessionHasErrors('service_id');
    ($this->charge)($this->s->technicianA, $job, ['kind' => 'additional', 'description' => 'Courier', 'amount' => '80.00'])->assertSessionHasErrors('service_id');
    expect(RepairLabor::count())->toBe(0);

    ($this->charge)($this->s->managerA, $job, ['kind' => 'additional', 'description' => 'Courier fee', 'amount' => '80.00'])->assertSessionHasNoErrors();
    $line = RepairLabor::firstOrFail();
    expect($line->kind)->toBe('additional')->and($line->service_id)->toBeNull()->and($line->amount)->toBe('80.00');
});

it('validates charges', function () {
    $job = ($this->job)();

    ($this->charge)($this->s->managerA, $job, ['description' => 'x', 'amount' => '0'])->assertSessionHasErrors('amount');
    ($this->charge)($this->s->managerA, $job, ['description' => 'x', 'amount' => 'abc'])->assertSessionHasErrors('amount');
    ($this->charge)($this->s->managerA, $job, ['description' => '', 'amount' => '10.00'])->assertSessionHasErrors('description');
    ($this->charge)($this->s->managerA, $job, ['description' => 'x'])->assertSessionHasErrors('amount');
    ($this->charge)($this->s->managerA, $job, ['kind' => 'weird', 'description' => 'x', 'amount' => '10.00'])->assertSessionHasErrors('kind');
    expect(RepairLabor::count())->toBe(0);
});

it('rejects inactive and foreign services', function () {
    $job = ($this->job)();
    $inactive = ($this->service)(['is_active' => false]);
    $foreign = Service::factory()->create();

    ($this->charge)($this->s->managerA, $job, ['service_id' => $inactive->id])->assertSessionHasErrors('service_id');
    ($this->charge)($this->s->managerA, $job, ['service_id' => $foreign->id])->assertSessionHasErrors('service_id');
    expect(RepairLabor::count())->toBe(0);
});

it('limits who can record charges and keeps branches isolated', function () {
    $job = ($this->job)();
    $service = ($this->service)();

    ($this->charge)($this->s->cashierA, $job, ['service_id' => $service->id])->assertForbidden();
    ($this->charge)($this->s->inventoryA, $job, ['service_id' => $service->id])->assertForbidden();

    $unassigned = ($this->job)(['technician_id' => null]);
    ($this->charge)($this->s->technicianA, $unassigned, ['service_id' => $service->id])->assertNotFound();

    $foreign = RepairJob::factory()->create(['branch_id' => $this->s->b->id]);
    ($this->charge)($this->s->managerA, $foreign, ['service_id' => $service->id])->assertNotFound();
    expect(RepairLabor::count())->toBe(0);
});

it('removes a charge and recalculates the balance', function () {
    $job = ($this->job)(['estimated_cost' => '1000.00']);
    ($this->charge)($this->s->managerA, $job, ['description' => 'Labor', 'amount' => '400.00']);
    ($this->charge)($this->s->managerA, $job, ['description' => 'Extra', 'amount' => '100.00']);
    expect($job->fresh()->balance)->toBe('500.00');

    $line = RepairLabor::where('description', 'Extra')->firstOrFail();
    $this->actingAs($this->s->managerA)->delete(route('repairs.charges.destroy', [$job, $line->id]))->assertSessionHasNoErrors();
    expect($job->fresh()->balance)->toBe('400.00');

    $last = RepairLabor::firstOrFail();
    $this->actingAs($this->s->managerA)->delete(route('repairs.charges.destroy', [$job, $last->id]));
    // With no charges left the estimate is the bill again.
    expect($job->fresh()->balance)->toBe('1000.00');
    $this->assertDatabaseHas('audit_logs', ['event' => 'repair_labor.deleted']);
});

it('refuses to remove a charge through another job or without permission', function () {
    $job = ($this->job)();
    $other = ($this->job)();
    ($this->charge)($this->s->managerA, $other, ['description' => 'Labor', 'amount' => '50.00']);
    $line = RepairLabor::firstOrFail();

    $this->actingAs($this->s->managerA)->delete(route('repairs.charges.destroy', [$job, $line->id]))->assertNotFound();
    $this->actingAs($this->s->cashierA)->delete(route('repairs.charges.destroy', [$other, $line->id]))->assertForbidden();
    expect(RepairLabor::count())->toBe(1);
});

it('uses the charges to decide the release balance', function () {
    $job = ($this->job)(['status_code' => 'ready_for_pickup', 'estimated_cost' => '0.00', 'balance' => '0.00']);
    // Closed to charging once released, but a ready job can still receive a final charge.
    ($this->charge)($this->s->managerA, $job, ['description' => 'Final cleaning', 'amount' => '60.00']);
    expect($job->fresh()->balance)->toBe('60.00');

    $this->actingAs($this->s->cashierA)->patch(route('repairs.status', $job), [
        'status' => 'released', 'from' => 'ready_for_pickup', 'confirm_name' => $job->customer->full_name,
    ])->assertSessionHasErrors('status');
});

it('sends diagnoses, charges and totals to the job page', function () {
    $job = ($this->job)();
    ($this->payJob)($job, '100.00');
    ($this->diagnose)($this->s->technicianA, $job);
    ($this->charge)($this->s->managerA, $job, ['description' => 'Labor', 'amount' => '300.00']);

    $this->actingAs($this->s->managerA)->get(route('repairs.show', $job))
        ->assertInertia(fn (Assert $p) => $p
            ->has('diagnoses', 1)->where('diagnoses.0.by', $this->s->technicianA->name)
            ->has('charges', 1)->where('charges.0.amount', '300.00')
            ->where('totals.estimate', '1000.00')->where('totals.charges', '300.00')->where('totals.balance', '200.00')
            ->where('can.diagnose', true)->where('can.recordCharges', true)->where('can.customCharges', true));

    $this->actingAs($this->s->cashierA)->get(route('repairs.show', $job))
        ->assertInertia(fn (Assert $p) => $p->where('can.diagnose', false)->where('can.recordCharges', false)->has('services', 0));
});
