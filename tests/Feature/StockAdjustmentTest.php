<?php

use App\Enums\MovementType;
use App\Models\InventoryAdjustment;
use App\Models\InventoryMovement;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\User;
use App\Services\InventoryService;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->s = scenario();
    $this->product = Product::factory()->create(['organization_id' => $this->s->organization->id, 'name' => 'Galaxy A12 screen', 'sku' => 'SCR-1']);
    $this->other = Product::factory()->create(['organization_id' => $this->s->organization->id, 'name' => 'USB cable', 'sku' => 'CAB-1']);
    app(InventoryService::class)->move($this->s->managerA, $this->s->a, $this->product, MovementType::PurchaseReceipt, 10, $this->s->a, '100.00');

    $this->payload = fn (string $reason, ?array $items = null, array $o = []) => [
        'branch_id' => $this->s->a->id,
        'reason' => $reason,
        'notes' => 'Because',
        'items' => $items ?? [['product_id' => $this->product->id, 'quantity' => 2]],
        ...$o,
    ];
    $this->record = fn ($user, string $reason, ?array $items = null, array $o = []) => $this->actingAs($user)->post(route('inventory.adjustments.store'), ($this->payload)($reason, $items, $o));
    $this->onHand = fn (?Product $p = null) => (int) InventoryStock::withoutGlobalScopes()->where('branch_id', $this->s->a->id)->where('product_id', ($p ?? $this->product)->id)->value('quantity_on_hand');
    $this->adjustment = fn () => InventoryAdjustment::withoutGlobalScopes()->latest('id')->firstOrFail();
    $this->lastMovement = fn () => InventoryMovement::withoutGlobalScopes()->latest('id')->firstOrFail();
});

it('posts damaged, internal-use and supplier-return stock at once with the right ledger type', function (string $reason, MovementType $type) {
    ($this->record)($this->s->inventoryA, $reason)->assertRedirect()->assertSessionHasNoErrors();

    $adjustment = ($this->adjustment)();
    expect($adjustment->adjustment_number)->toMatch('/^AAA-AD-\d{6}-0001$/')
        ->and($adjustment->status)->toBe('approved')
        ->and($adjustment->approved_by)->toBe($this->s->inventoryA->id)
        ->and(($this->onHand)())->toBe(8);

    $m = ($this->lastMovement)();
    expect($m->movement_type)->toBe($type)->and($m->quantity)->toBe(-2)->and($m->unit_cost)->toBe('100.0000')
        ->and($m->reference_type)->toBe(InventoryAdjustment::class)->and($m->reference_id)->toBe($adjustment->id);

    $this->assertDatabaseHas('audit_logs', ['event' => 'inventory.adjustment_posted', 'auditable_id' => $adjustment->id]);
})->with([
    'damaged' => ['damaged', MovementType::Damaged],
    'internal use' => ['internal_use', MovementType::Issue],
    'supplier return' => ['supplier_return', MovementType::ReturnOut],
]);

it('returns customer stock at the current average cost unless a cost is given', function () {
    ($this->record)($this->s->inventoryA, 'customer_return')->assertSessionHasNoErrors();
    $m = ($this->lastMovement)();
    expect($m->movement_type)->toBe(MovementType::ReturnIn)->and($m->quantity)->toBe(2)->and($m->unit_cost)->toBe('100.0000')
        ->and(($this->onHand)())->toBe(12);

    ($this->record)($this->s->inventoryA, 'customer_return', [['product_id' => $this->product->id, 'quantity' => 4, 'unit_cost' => '70.00']]);
    // (12 x 100 + 4 x 70) / 16 = 92.5
    expect((string) InventoryStock::withoutGlobalScopes()->where('product_id', $this->product->id)->value('average_cost'))->toBe('92.5000');
});

it('blocks an immediate removal that stock cannot cover and saves nothing', function () {
    ($this->record)($this->s->inventoryA, 'damaged', [['product_id' => $this->product->id, 'quantity' => 11]])->assertSessionHasErrors('items');

    expect(($this->onHand)())->toBe(10)
        ->and(InventoryAdjustment::withoutGlobalScopes()->count())->toBe(0)
        ->and(InventoryMovement::withoutGlobalScopes()->count())->toBe(1);
});

it('keeps lost, found and correction pending, without touching stock', function (string $reason) {
    ($this->record)($this->s->inventoryA, $reason, [['product_id' => $this->product->id, 'quantity' => 2]])->assertSessionHasNoErrors();

    expect(($this->adjustment)()->status)->toBe('pending')
        ->and(($this->onHand)())->toBe(10)
        ->and(InventoryMovement::withoutGlobalScopes()->count())->toBe(1);
})->with(['lost', 'found', 'correction']);

it('requires an explanation for anything that needs approval', function () {
    ($this->record)($this->s->inventoryA, 'lost', null, ['notes' => ''])->assertSessionHasErrors('notes');
    ($this->record)($this->s->inventoryA, 'damaged', null, ['notes' => ''])->assertSessionHasNoErrors();
});

it('lets a manager approve another person\'s request, which posts the stock', function () {
    ($this->record)($this->s->inventoryA, 'lost', [['product_id' => $this->product->id, 'quantity' => 3]]);
    $adjustment = ($this->adjustment)();

    $this->actingAs($this->s->managerA)->post(route('inventory.adjustments.approve', $adjustment))->assertSessionHasNoErrors();

    $adjustment->refresh();
    expect($adjustment->status)->toBe('approved')->and($adjustment->approved_by)->toBe($this->s->managerA->id)
        ->and(($this->onHand)())->toBe(7);
    $m = ($this->lastMovement)();
    expect($m->movement_type)->toBe(MovementType::AdjustmentLoss)->and($m->quantity)->toBe(-3)->and($m->created_by)->toBe($this->s->managerA->id);
});

it('values found stock at the average cost, and applies a correction in either direction', function () {
    ($this->record)($this->s->inventoryA, 'found', [['product_id' => $this->product->id, 'quantity' => 5]]);
    $this->actingAs($this->s->managerA)->post(route('inventory.adjustments.approve', ($this->adjustment)()));
    expect(($this->onHand)())->toBe(15)->and(($this->lastMovement)()->movement_type)->toBe(MovementType::AdjustmentGain)
        ->and(($this->lastMovement)()->unit_cost)->toBe('100.0000');

    ($this->record)($this->s->inventoryA, 'correction', [['product_id' => $this->product->id, 'quantity' => -4]]);
    $this->actingAs($this->s->managerA)->post(route('inventory.adjustments.approve', ($this->adjustment)()));
    expect(($this->onHand)())->toBe(11)->and(($this->lastMovement)()->movement_type)->toBe(MovementType::AdjustmentLoss);

    ($this->record)($this->s->inventoryA, 'correction', [['product_id' => $this->product->id, 'quantity' => 3]]);
    $this->actingAs($this->s->managerA)->post(route('inventory.adjustments.approve', ($this->adjustment)()));
    expect(($this->onHand)())->toBe(14);

    ($this->record)($this->s->inventoryA, 'correction', [['product_id' => $this->product->id, 'quantity' => 0]])->assertSessionHasErrors('items.0.quantity');
});

it('stops people approving their own request, except an all-branch owner', function () {
    ($this->record)($this->s->managerA, 'lost');
    $own = ($this->adjustment)();

    $this->actingAs($this->s->managerA)->post(route('inventory.adjustments.approve', $own))->assertSessionHasErrors('adjustment');
    expect($own->fresh()->status)->toBe('pending')->and(($this->onHand)())->toBe(10);

    $second = User::factory()->forBranch($this->s->a, 'Branch Manager')->create();
    $this->actingAs($second)->post(route('inventory.adjustments.approve', $own))->assertSessionHasNoErrors();
    expect($own->fresh()->status)->toBe('approved');

    ($this->record)($this->s->owner, 'lost');
    $ownersOwn = ($this->adjustment)();
    $this->actingAs($this->s->owner)->post(route('inventory.adjustments.approve', $ownersOwn))->assertSessionHasNoErrors();
    expect($ownersOwn->fresh()->status)->toBe('approved');
});

it('keeps a request pending when approval would take stock below zero', function () {
    ($this->record)($this->s->inventoryA, 'lost', [['product_id' => $this->product->id, 'quantity' => 6]]);
    $first = ($this->adjustment)();
    ($this->record)($this->s->inventoryA, 'lost', [['product_id' => $this->product->id, 'quantity' => 6]]);
    $second = ($this->adjustment)();

    $this->actingAs($this->s->managerA)->post(route('inventory.adjustments.approve', $first))->assertSessionHasNoErrors();
    $this->post(route('inventory.adjustments.approve', $second))->assertSessionHasErrors('adjustment');

    expect($second->fresh()->status)->toBe('pending')->and(($this->onHand)())->toBe(4);
});

it('cannot decide the same request twice', function () {
    ($this->record)($this->s->inventoryA, 'lost');
    $adjustment = ($this->adjustment)();

    $this->actingAs($this->s->managerA)->post(route('inventory.adjustments.approve', $adjustment))->assertSessionHasNoErrors();
    $this->post(route('inventory.adjustments.approve', $adjustment))->assertSessionHasErrors('adjustment');
    $this->post(route('inventory.adjustments.reject', $adjustment), ['note' => 'no'])->assertSessionHasErrors('adjustment');

    expect(($this->onHand)())->toBe(8);
});

it('rejects a request with a reason and leaves stock alone', function () {
    ($this->record)($this->s->inventoryA, 'lost');
    $adjustment = ($this->adjustment)();

    $this->actingAs($this->s->managerA)->post(route('inventory.adjustments.reject', $adjustment), ['note' => ''])->assertSessionHasErrors('note');
    $this->post(route('inventory.adjustments.reject', $adjustment), ['note' => 'Counted again, it is there'])->assertSessionHasNoErrors();

    $adjustment->refresh();
    expect($adjustment->status)->toBe('rejected')->and($adjustment->decision_note)->toBe('Counted again, it is there')
        ->and(($this->onHand)())->toBe(10)->and(InventoryMovement::withoutGlobalScopes()->count())->toBe(1);
    $this->assertDatabaseHas('audit_logs', ['event' => 'inventory.adjustment_rejected', 'auditable_id' => $adjustment->id]);
});

it('checks the permission for each reason', function () {
    foreach ([$this->s->cashierA, $this->s->technicianA] as $user) {
        foreach (['damaged', 'customer_return', 'lost'] as $reason) {
            ($this->record)($user, $reason)->assertForbidden();
        }
        $this->actingAs($user)->get(route('inventory.adjustments.create'))->assertForbidden();
    }

    // Inventory staff may record everything but may not decide.
    ($this->record)($this->s->inventoryA, 'lost');
    $this->actingAs($this->s->inventoryA)->post(route('inventory.adjustments.approve', ($this->adjustment)()))->assertForbidden();
    $this->post(route('inventory.adjustments.reject', ($this->adjustment)()), ['note' => 'x'])->assertForbidden();

    expect(InventoryAdjustment::withoutGlobalScopes()->count())->toBe(1);
});

it('rejects an unknown reason, another branch and bad lines', function () {
    ($this->record)($this->s->managerA, 'because')->assertSessionHasErrors('reason');
    ($this->record)($this->s->managerA, 'damaged', null, ['branch_id' => $this->s->b->id])->assertSessionHasErrors('branch_id');
    ($this->record)($this->s->managerA, 'damaged', [['product_id' => $this->product->id, 'quantity' => 0]])->assertSessionHasErrors('items.0.quantity');
    ($this->record)($this->s->managerA, 'damaged', [['product_id' => $this->product->id, 'quantity' => -1]])->assertSessionHasErrors('items.0.quantity');
    ($this->record)($this->s->managerA, 'damaged', [['product_id' => $this->product->id, 'quantity' => 1], ['product_id' => $this->product->id, 'quantity' => 1]])->assertSessionHasErrors('items.0.product_id');
    ($this->record)($this->s->managerA, 'damaged', [])->assertSessionHasErrors('items');

    expect(InventoryAdjustment::withoutGlobalScopes()->count())->toBe(0);
});

it('keeps adjustments inside the branch', function () {
    ($this->record)($this->s->owner, 'lost', null, ['branch_id' => $this->s->b->id]);
    $foreign = ($this->adjustment)();

    $this->actingAs($this->s->managerA)->get(route('inventory.adjustments.show', $foreign))->assertNotFound();
    $this->post(route('inventory.adjustments.approve', $foreign))->assertNotFound();
    $this->post(route('inventory.adjustments.reject', $foreign), ['note' => 'x'])->assertNotFound();
    $this->get(route('inventory.adjustments.index'))->assertInertia(fn (Assert $page) => $page->where('adjustments.total', 0));
});

it('lists pending requests first and shows the details', function () {
    ($this->record)($this->s->inventoryA, 'damaged');
    ($this->record)($this->s->inventoryA, 'lost');
    $pending = ($this->adjustment)();

    $this->actingAs($this->s->managerA)->get(route('inventory.adjustments.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('inventory/adjustments/Index')
            ->where('adjustments.total', 2)->where('adjustments.data.0.status', 'pending')->where('adjustments.data.1.status', 'approved')
            ->where('can.create', true));

    $this->get(route('inventory.adjustments.index', ['status' => 'approved', 'reason' => 'damaged']))->assertInertia(fn (Assert $page) => $page->where('adjustments.total', 1));
    $this->get(route('inventory.adjustments.show', $pending))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('inventory/adjustments/Show')
            ->where('adjustment.status', 'pending')->where('adjustment.items.0.quantity_change', -2)
            ->where('can.decide', true)->where('can.ownRequest', false));

    $this->actingAs($this->s->cashierA)->get(route('inventory.adjustments.index'))->assertForbidden();
});

it('shows each user only the reasons they may record', function () {
    $this->actingAs($this->s->inventoryA)->get(route('inventory.adjustments.create'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('inventory/adjustments/Create')->has('reasons', 7));
});
