<?php

use App\Enums\MovementType;
use App\Models\InventoryMovement;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\RepairJob;
use App\Models\RepairPart;
use App\Services\SettingsService;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->s = scenario();
    $this->screen = Product::factory()->create(['organization_id' => $this->s->organization->id, 'name' => 'Galaxy A12 screen', 'sku' => 'SCR-1', 'selling_price' => '250.00']);
    $this->job = fn (array $o = []) => RepairJob::factory()->create([
        'branch_id' => $this->s->a->id, 'received_by' => $this->s->cashierA->id, 'technician_id' => $this->s->technicianA->id,
        'status_code' => 'in_progress', 'estimated_cost' => '100.00', 'down_payment' => '0.00', 'balance' => '100.00', ...$o,
    ]);
    // Ten screens arrive at a cost of 100.00 each.
    $this->actingAs($this->s->managerA)->post(route('inventory.receiving.store'), [
        'branch_id' => $this->s->a->id, 'reason' => 'Opening stock',
        'items' => [['product_id' => $this->screen->id, 'quantity' => 10, 'unit_cost' => '100.00']],
    ])->assertSessionHasNoErrors();
    $this->stock = fn () => InventoryStock::withoutGlobalScopes()->where('branch_id', $this->s->a->id)->where('product_id', $this->screen->id)->first();
    $this->use = fn ($user, RepairJob $job, array $o = []) => $this->actingAs($user)->post(route('repairs.parts.store', $job), ['product_id' => $this->screen->id, 'quantity' => 2, ...$o]);
});

it('takes the part from stock, prices it from the catalog and adds it to the bill', function () {
    $job = ($this->job)();

    ($this->use)($this->s->technicianA, $job)->assertSessionHasNoErrors();

    $part = RepairPart::query()->firstOrFail();
    $movement = InventoryMovement::withoutGlobalScopes()->findOrFail($part->inventory_movement_id);
    expect(($this->stock)()->quantity_on_hand)->toBe(8)
        ->and($part->status)->toBe('consumed')->and($part->unit_price)->toBe('250.00')->and($part->unit_cost)->toBe('100.00')
        ->and($movement->movement_type)->toBe(MovementType::RepairConsumption)->and($movement->quantity)->toBe(-2)
        ->and($movement->reference_type)->toBe(RepairPart::class)->and($movement->reference_id)->toBe($part->id)
        // The parts are the bill now: 2 x 250.00.
        ->and($job->fresh()->balance)->toBe('500.00');
});

it('returns a part at the cost it left at and takes it off the bill', function () {
    $job = ($this->job)();
    ($this->use)($this->s->technicianA, $job);
    $part = RepairPart::query()->firstOrFail();

    $this->post(route('repairs.parts.return', [$job, $part]), [])->assertSessionHasErrors('reason');
    $this->post(route('repairs.parts.return', [$job, $part]), ['reason' => 'Wrong part'])->assertSessionHasNoErrors();

    $reversal = InventoryMovement::withoutGlobalScopes()->where('movement_type', MovementType::RepairReversal->value)->firstOrFail();
    expect(($this->stock)()->quantity_on_hand)->toBe(10)
        ->and($part->fresh()->status)->toBe('reversed')->and($part->fresh()->reversal_reason)->toBe('Wrong part')->and($part->fresh()->reversed_by)->toBe($this->s->technicianA->id)
        ->and($reversal->quantity)->toBe(2)->and($reversal->unit_cost)->toBe('100.0000')
        ->and($job->fresh()->balance)->toBe('100.00')
        // The original ledger line stays.
        ->and(InventoryMovement::withoutGlobalScopes()->count())->toBe(3);
    $this->assertDatabaseHas('audit_logs', ['event' => 'repair_part.reversed', 'auditable_id' => $part->id]);

    // A part can only be returned once.
    $this->post(route('repairs.parts.return', [$job, $part]), ['reason' => 'again'])->assertSessionHasErrors('part');
    expect(($this->stock)()->quantity_on_hand)->toBe(10);
});

it('lets a job be cancelled once its parts are returned', function () {
    $job = ($this->job)();
    ($this->use)($this->s->technicianA, $job);
    $remark = ['remarks' => 'Customer withdrew'];

    $this->actingAs($this->s->managerA)->patch(route('repairs.status', $job), ['status' => 'cancelled', 'from' => 'in_progress', ...$remark])->assertSessionHasErrors('status');
    $this->post(route('repairs.parts.return', [$job, RepairPart::query()->firstOrFail()]), ['reason' => 'Not needed']);
    $this->patch(route('repairs.status', $job), ['status' => 'cancelled', 'from' => 'in_progress', ...$remark])->assertSessionHasNoErrors();

    expect($job->fresh()->status_code)->toBe('cancelled');
});

it('refuses a part that is not on the shelf and leaves nothing behind', function () {
    $job = ($this->job)();

    ($this->use)($this->s->technicianA, $job, ['quantity' => 11])->assertSessionHasErrors('quantity');

    expect(($this->stock)()->quantity_on_hand)->toBe(10)->and(RepairPart::query()->count())->toBe(0)->and($job->fresh()->balance)->toBe('100.00');
});

it('lets only someone with the permission and the branch setting overdraw stock', function () {
    $job = ($this->job)();

    // The technician lacks inventory.allow-negative, so the flag changes nothing.
    ($this->use)($this->s->technicianA, $job, ['quantity' => 11, 'allow_negative' => true])->assertSessionHasErrors('quantity');

    // The manager has the permission, but the branch has not switched it on.
    ($this->use)($this->s->managerA, $job, ['quantity' => 11, 'allow_negative' => true])->assertSessionHasErrors('quantity');

    app(SettingsService::class)->updateBranch($this->s->a, ['allow_negative_stock' => true]);
    ($this->use)($this->s->managerA, $job, ['quantity' => 11, 'allow_negative' => true])->assertSessionHasNoErrors();
    expect(($this->stock)()->quantity_on_hand)->toBe(-1);
});

it('keeps the catalog price unless the user may override it', function () {
    $job = ($this->job)();

    ($this->use)($this->s->technicianA, $job, ['quantity' => 1, 'unit_price' => '1.00'])->assertSessionHasErrors('unit_price');
    expect(RepairPart::query()->count())->toBe(0);

    ($this->use)($this->s->managerA, $job, ['quantity' => 1, 'unit_price' => '180.00'])->assertSessionHasNoErrors();
    expect(RepairPart::query()->firstOrFail()->unit_price)->toBe('180.00')->and($job->fresh()->balance)->toBe('180.00');
});

it('records no charge for a part used on a warranty claim', function () {
    $original = ($this->job)(['status_code' => 'released']);
    $claim = ($this->job)(['original_repair_job_id' => $original->id, 'estimated_cost' => '0.00', 'balance' => '0.00']);

    ($this->use)($this->s->technicianA, $claim)->assertSessionHasNoErrors();

    expect(RepairPart::query()->firstOrFail()->unit_price)->toBe('0.00')->and(($this->stock)()->quantity_on_hand)->toBe(8);
});

it('blocks parts on closed jobs, for staff who may not, and across branches', function () {
    $job = ($this->job)();
    ($this->use)($this->s->cashierA, $job)->assertForbidden();
    ($this->use)($this->s->inventoryA, $job)->assertForbidden();

    $closed = ($this->job)(['status_code' => 'released']);
    ($this->use)($this->s->technicianA, $closed)->assertForbidden();

    $other = ($this->job)(['branch_id' => $this->s->b->id, 'technician_id' => $this->s->technicianA->id]);
    ($this->use)($this->s->managerA, $other)->assertNotFound();

    expect(RepairPart::query()->count())->toBe(0)->and(($this->stock)()->quantity_on_hand)->toBe(10);
});

it('validates a part', function (array $override, string $field) {
    ($this->use)($this->s->technicianA, ($this->job)(), $override)->assertSessionHasErrors($field);

    expect(RepairPart::query()->count())->toBe(0);
})->with([
    'no product' => [['product_id' => null], 'product_id'],
    'zero quantity' => [['quantity' => 0], 'quantity'],
    'fractional quantity' => [['quantity' => 1.5], 'quantity'],
    'negative price' => [['unit_price' => '-5'], 'unit_price'],
]);

it('shows the parts and what the user may do on the job page', function () {
    $job = ($this->job)();
    ($this->use)($this->s->technicianA, $job);

    $this->get(route('repairs.show', $job))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('repairs/Show')->has('parts', 1)->where('parts.0.name', 'Galaxy A12 screen')->where('parts.0.quantity', 2)
        ->where('totals.parts', '500.00')->where('can.recordCharges', true)->where('can.allowNegative', false));
});

it('searches products with their selling price for the part picker', function () {
    $this->actingAs($this->s->technicianA)->getJson(route('inventory.products.search', ['q' => 'Galaxy', 'branch_id' => $this->s->a->id]))
        ->assertOk()->assertJsonPath('products.0.selling_price', '250.00')->assertJsonPath('products.0.on_hand', null);
});
