<?php

use App\Enums\MovementType;
use App\Enums\NotificationType;
use App\Models\Branch;
use App\Models\InventoryAdjustment;
use App\Models\InventoryMovement;
use App\Models\InventoryStock;
use App\Models\InventoryTransfer;
use App\Models\Product;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\NotificationPreferences;
use App\Support\NotificationItem;
use Illuminate\Notifications\DatabaseNotification;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->s = scenario();
    $this->service = app(InventoryService::class);
    $this->product = Product::factory()->create(['organization_id' => $this->s->organization->id, 'name' => 'Galaxy A12 screen', 'sku' => 'SCR-1']);
    $this->cable = Product::factory()->create(['organization_id' => $this->s->organization->id, 'name' => 'USB cable', 'sku' => 'CAB-1']);

    // Branch A holds 10 screens at 100 each. Branch B has a manager of its own and stock staff.
    $this->service->move($this->s->managerA, $this->s->a, $this->product, MovementType::PurchaseReceipt, 10, $this->s->a, '100.00');
    $this->inventoryB = User::factory()->forBranch($this->s->b, 'Inventory Staff')->create();

    $this->request = fn ($user, ?array $items = null, ?Branch $from = null, ?Branch $to = null, array $o = []) => $this->actingAs($user)->post(route('inventory.transfers.store'), [
        'from_branch_id' => ($from ?? $this->s->a)->id,
        'to_branch_id' => ($to ?? $this->s->b)->id,
        'items' => $items ?? [['product_id' => $this->product->id, 'quantity' => 4]],
        ...$o,
    ]);
    $this->transfer = fn () => InventoryTransfer::withoutGlobalScopes()->latest('id')->firstOrFail();
    $this->act = fn ($user, string $action, InventoryTransfer $t, array $data = []) => $this->actingAs($user)->post(route("inventory.transfers.{$action}", $t), $data);
    $this->onHand = fn (Branch $b, ?Product $p = null) => (int) InventoryStock::withoutGlobalScopes()->where('branch_id', $b->id)->where('product_id', ($p ?? $this->product)->id)->value('quantity_on_hand');
    $this->avg = fn (Branch $b) => (string) InventoryStock::withoutGlobalScopes()->where('branch_id', $b->id)->where('product_id', $this->product->id)->value('average_cost');

    // Walks a transfer to the "on its way" state.
    $this->ship = function (?array $items = null, array $quantities = []) {
        ($this->request)($this->s->managerB, $items);
        $t = ($this->transfer)();
        ($this->act)($this->s->managerA, 'approve', $t);
        ($this->act)($this->s->inventoryA, 'release', $t, ['quantities' => $quantities]);

        return $t->fresh();
    };
});

it('moves stock from one branch to another through request, approval, release and receipt', function () {
    ($this->request)($this->s->managerB)->assertRedirect()->assertSessionHasNoErrors();
    $t = ($this->transfer)();
    expect($t->transfer_number)->toMatch('/^AAA-TR-\d{6}-0001$/')->and($t->status)->toBe('requested')
        ->and($t->from_branch_id)->toBe($this->s->a->id)->and($t->to_branch_id)->toBe($this->s->b->id)
        ->and(($this->onHand)($this->s->a))->toBe(10);

    ($this->act)($this->s->managerA, 'approve', $t)->assertSessionHasNoErrors();
    expect($t->fresh()->status)->toBe('approved')->and($t->fresh()->approved_by)->toBe($this->s->managerA->id)->and(($this->onHand)($this->s->a))->toBe(10);

    ($this->act)($this->s->inventoryA, 'release', $t)->assertSessionHasNoErrors();
    $t->refresh();
    expect($t->status)->toBe('in_transit')->and($t->released_by)->toBe($this->s->inventoryA->id)
        ->and(($this->onHand)($this->s->a))->toBe(6)->and(($this->onHand)($this->s->b))->toBe(0);
    $out = InventoryMovement::withoutGlobalScopes()->where('movement_type', 'transfer_out')->firstOrFail();
    expect($out->quantity)->toBe(-4)->and($out->unit_cost)->toBe('100.0000')->and($out->reference_type)->toBe(InventoryTransfer::class)->and($out->reference_id)->toBe($t->id)
        ->and($t->items->first()->unit_cost)->toBe('100.0000');

    ($this->act)($this->inventoryB, 'receive', $t)->assertSessionHasNoErrors();
    $t->refresh();
    expect($t->status)->toBe('received')->and($t->received_by)->toBe($this->inventoryB->id)->and($t->has_discrepancy)->toBeFalse()
        ->and(($this->onHand)($this->s->b))->toBe(4)->and(($this->avg)($this->s->b))->toBe('100.0000')->and(($this->onHand)($this->s->a))->toBe(6);
    $in = InventoryMovement::withoutGlobalScopes()->where('movement_type', 'transfer_in')->firstOrFail();
    expect($in->quantity)->toBe(4)->and($in->branch_id)->toBe($this->s->b->id)->and($in->reference_id)->toBe($t->id);

    foreach (['requested', 'approved', 'released', 'received'] as $step) {
        $this->assertDatabaseHas('audit_logs', ['event' => "inventory.transfer_{$step}", 'auditable_id' => $t->id]);
    }
    $this->artisan('inventory:reconcile')->assertSuccessful();
});

it('carries the source cost into the destination average', function () {
    $this->service->move($this->s->managerB, $this->s->b, $this->product, MovementType::PurchaseReceipt, 4, $this->s->b, '50.00');
    ($this->ship)();
    ($this->act)($this->s->managerB, 'receive', ($this->transfer)());

    // (4 x 50 + 4 x 100) / 8 = 75
    expect(($this->onHand)($this->s->b))->toBe(8)->and(($this->avg)($this->s->b))->toBe('75.0000');
});

it('lets the sender release a smaller quantity', function () {
    ($this->request)($this->s->managerB);
    $t = ($this->transfer)();
    ($this->act)($this->s->managerA, 'approve', $t);
    $item = $t->items->first();

    ($this->act)($this->s->inventoryA, 'release', $t, ['quantities' => [$item->id => 3]])->assertSessionHasNoErrors();

    expect(($this->onHand)($this->s->a))->toBe(7)->and($item->fresh()->quantity_released)->toBe(3);
    ($this->act)($this->s->managerB, 'receive', $t)->assertSessionHasNoErrors();
    expect(($this->onHand)($this->s->b))->toBe(3)->and($t->fresh()->has_discrepancy)->toBeFalse();
});

it('flags a short receipt, needs a note for it, and can be resolved once by a manager', function () {
    $t = ($this->ship)();
    $item = $t->items->first();

    // The missing units need an explanation, and nothing is saved without it.
    ($this->act)($this->s->managerB, 'receive', $t, ['received' => [$item->id => ['quantity' => 2]]])->assertSessionHasErrors("received.{$item->id}.note");
    expect($t->fresh()->status)->toBe('in_transit')->and(($this->onHand)($this->s->b))->toBe(0);

    ($this->act)($this->s->managerB, 'receive', $t, ['received' => [$item->id => ['quantity' => 2, 'note' => 'Box was open, two screens cracked']]])->assertSessionHasNoErrors();
    $t->refresh();
    expect($t->status)->toBe('received')->and($t->has_discrepancy)->toBeTrue()->and($t->discrepancy_resolved_at)->toBeNull()
        ->and(($this->onHand)($this->s->a))->toBe(6)->and(($this->onHand)($this->s->b))->toBe(2)
        ->and($item->fresh()->quantity_received)->toBe(2)->and($item->fresh()->discrepancy_note)->toBe('Box was open, two screens cracked')
        ->and($item->fresh()->shortfall())->toBe(2);

    // Staff without transfers.approve cannot close it.
    ($this->act)($this->inventoryB, 'resolve', $t, ['note' => 'ok'])->assertForbidden();
    ($this->act)($this->s->managerB, 'resolve', $t, ['note' => ''])->assertSessionHasErrors('note');
    ($this->act)($this->s->managerB, 'resolve', $t, ['note' => 'Supplier claim filed'])->assertSessionHasNoErrors();
    $t->refresh();
    expect($t->discrepancy_resolved_at)->not->toBeNull()->and($t->discrepancy_resolved_by)->toBe($this->s->managerB->id)->and($t->resolution_note)->toBe('Supplier claim filed');
    ($this->act)($this->s->managerB, 'resolve', $t, ['note' => 'again'])->assertSessionHasErrors('transfer');
    $this->artisan('inventory:reconcile')->assertSuccessful();
});

it('cannot receive more than was sent, or resolve a transfer that matched', function () {
    $t = ($this->ship)();
    $item = $t->items->first();

    ($this->act)($this->s->managerB, 'receive', $t, ['received' => [$item->id => ['quantity' => 5]]])->assertSessionHasErrors("received.{$item->id}.quantity");
    expect(($this->onHand)($this->s->b))->toBe(0);

    ($this->act)($this->s->managerB, 'receive', $t)->assertSessionHasNoErrors();
    ($this->act)($this->s->managerB, 'resolve', $t, ['note' => 'x'])->assertSessionHasErrors('transfer');
});

it('lets someone at the receiving end send the stock back as nothing received', function () {
    $t = ($this->ship)();
    $item = $t->items->first();

    ($this->act)($this->s->managerB, 'receive', $t, ['received' => [$item->id => ['quantity' => 0, 'note' => 'Never arrived']]])->assertSessionHasNoErrors();

    expect($t->fresh()->has_discrepancy)->toBeTrue()->and(($this->onHand)($this->s->b))->toBe(0)->and(($this->onHand)($this->s->a))->toBe(6)
        ->and(InventoryMovement::withoutGlobalScopes()->where('movement_type', 'transfer_in')->count())->toBe(0);
});

it('validates a transfer request', function (array $override, string $field) {
    ($this->request)($this->s->managerB, null, null, null, $override)->assertSessionHasErrors($field);

    expect(InventoryTransfer::withoutGlobalScopes()->count())->toBe(0);
})->with([
    'same branch' => [['to_branch_id' => 'SAME'], 'to_branch_id'],
    'unknown branch' => [['to_branch_id' => 999999], 'to_branch_id'],
    'no items' => [['items' => []], 'items'],
    'zero quantity' => [['items' => [['product_id' => 1, 'quantity' => 0]]], 'items.0.quantity'],
    'unknown product' => [['items' => [['product_id' => 999999, 'quantity' => 1]]], 'items.0.product_id'],
]);

it('rejects duplicate lines and a transfer between two branches the user does not work in', function () {
    ($this->request)($this->s->managerB, [['product_id' => $this->product->id, 'quantity' => 1], ['product_id' => $this->product->id, 'quantity' => 1]])
        ->assertSessionHasErrors('items.0.product_id');

    $c = Branch::factory()->for($this->s->organization)->create(['code' => 'CCC', 'name' => 'Charlie']);
    ($this->request)($this->s->managerB, null, $this->s->a, $c)->assertSessionHasErrors('to_branch_id');
    // An all-branch owner may arrange any two.
    ($this->request)($this->s->owner, null, $this->s->a, $c)->assertSessionHasNoErrors();
});

it('checks the permission and the branch for every step', function () {
    foreach ([$this->s->cashierA, $this->s->technicianA] as $user) {
        ($this->request)($user)->assertForbidden();
        $this->actingAs($user)->get(route('inventory.transfers.create'))->assertForbidden();
        $this->actingAs($user)->get(route('inventory.transfers.index'))->assertForbidden();
    }

    ($this->request)($this->s->inventoryA)->assertSessionHasNoErrors();
    $t = ($this->transfer)();
    // Inventory staff can request and send, but not approve.
    ($this->act)($this->s->inventoryA, 'approve', $t)->assertForbidden();
    // The receiving branch's manager cannot approve for the sending branch.
    ($this->act)($this->s->managerB, 'approve', $t)->assertForbidden();
    ($this->act)($this->s->managerA, 'approve', $t);

    // Nobody at the receiving branch can send A's stock, and the sender cannot receive for B.
    ($this->act)($this->s->managerB, 'release', $t)->assertForbidden();
    ($this->act)($this->s->inventoryA, 'release', $t);
    ($this->act)($this->s->inventoryA, 'receive', $t)->assertForbidden();
    ($this->act)($this->s->managerA, 'receive', $t)->assertForbidden();
    ($this->act)($this->inventoryB, 'receive', $t)->assertSessionHasNoErrors();

    expect($t->fresh()->status)->toBe('received');
});

it('stops people approving their own request, except an all-branch owner', function () {
    ($this->request)($this->s->managerA, null, $this->s->b, $this->s->a);   // A asks B to send to A
    $own = ($this->transfer)();

    // managerA requested it and also works in neither the sending branch... they must be in the sending branch to approve.
    ($this->act)($this->s->managerA, 'approve', $own)->assertForbidden();

    ($this->request)($this->s->managerA, null, $this->s->a, $this->s->b);   // A sends to B, A approves
    $mine = ($this->transfer)();
    ($this->act)($this->s->managerA, 'approve', $mine)->assertSessionHasErrors('transfer');
    expect($mine->fresh()->status)->toBe('requested');

    ($this->act)($this->s->owner, 'approve', $mine)->assertSessionHasNoErrors();
    expect($mine->fresh()->status)->toBe('approved');

    ($this->request)($this->s->owner);
    $owners = ($this->transfer)();
    ($this->act)($this->s->owner, 'approve', $owners)->assertSessionHasNoErrors();
});

it('rejects a request with a reason', function () {
    ($this->request)($this->s->managerB);
    $t = ($this->transfer)();

    ($this->act)($this->s->managerA, 'reject', $t, ['note' => ''])->assertSessionHasErrors('note');
    ($this->act)($this->s->managerA, 'reject', $t, ['note' => 'We need them here'])->assertSessionHasNoErrors();

    expect($t->fresh()->status)->toBe('rejected')->and($t->fresh()->decision_note)->toBe('We need them here');
    ($this->act)($this->s->managerA, 'approve', $t)->assertSessionHasErrors('transfer');
    ($this->act)($this->s->inventoryA, 'release', $t)->assertSessionHasErrors('transfer');
    expect(($this->onHand)($this->s->a))->toBe(10);
});

it('lets the requester or the sending manager cancel until the stock is sent', function () {
    ($this->request)($this->s->managerB);
    $t = ($this->transfer)();
    ($this->act)($this->s->cashierB, 'cancel', $t)->assertForbidden();
    ($this->act)($this->s->managerB, 'cancel', $t, ['note' => 'No longer needed'])->assertSessionHasNoErrors();
    expect($t->fresh()->status)->toBe('cancelled');

    ($this->request)($this->s->managerB);
    $second = ($this->transfer)();
    ($this->act)($this->s->managerA, 'approve', $second);
    ($this->act)($this->s->managerA, 'cancel', $second)->assertSessionHasNoErrors();
    expect($second->fresh()->status)->toBe('cancelled')->and(($this->onHand)($this->s->a))->toBe(10);

    $shipped = ($this->ship)();
    ($this->act)($this->s->managerB, 'cancel', $shipped)->assertSessionHasErrors('transfer');
    expect($shipped->fresh()->status)->toBe('in_transit');
});

it('keeps an approved transfer approved when the source cannot cover it', function () {
    ($this->request)($this->s->managerB, [['product_id' => $this->product->id, 'quantity' => 11]]);
    $t = ($this->transfer)();
    ($this->act)($this->s->managerA, 'approve', $t);

    ($this->act)($this->s->inventoryA, 'release', $t)->assertSessionHasErrors('items');

    expect($t->fresh()->status)->toBe('approved')->and(($this->onHand)($this->s->a))->toBe(10)
        ->and(InventoryMovement::withoutGlobalScopes()->where('movement_type', 'transfer_out')->count())->toBe(0);
});

it('rolls back everything when one line cannot be sent', function () {
    $this->service->move($this->s->managerA, $this->s->a, $this->cable, MovementType::PurchaseReceipt, 1, $this->s->a, '10.00');
    ($this->request)($this->s->managerB, [['product_id' => $this->product->id, 'quantity' => 4], ['product_id' => $this->cable->id, 'quantity' => 5]]);
    $t = ($this->transfer)();
    ($this->act)($this->s->managerA, 'approve', $t);

    ($this->act)($this->s->inventoryA, 'release', $t)->assertSessionHasErrors('items');

    // The screens were released before the cable line failed. Both must be undone.
    expect(($this->onHand)($this->s->a))->toBe(10)->and(($this->onHand)($this->s->a, $this->cable))->toBe(1)
        ->and($t->items()->sum('quantity_released'))->toBe(0);
});

it('refuses to send nothing or more than was asked', function () {
    ($this->request)($this->s->managerB);
    $t = ($this->transfer)();
    ($this->act)($this->s->managerA, 'approve', $t);
    $item = $t->items->first();

    ($this->act)($this->s->inventoryA, 'release', $t, ['quantities' => [$item->id => 0]])->assertSessionHasErrors('items');
    ($this->act)($this->s->inventoryA, 'release', $t, ['quantities' => [$item->id => 5]])->assertSessionHasErrors('items');
    expect($t->fresh()->status)->toBe('approved')->and(($this->onHand)($this->s->a))->toBe(10);
});

it('cannot be released or received twice', function () {
    $t = ($this->ship)();

    ($this->act)($this->s->inventoryA, 'release', $t)->assertSessionHasErrors('transfer');
    ($this->act)($this->s->managerB, 'receive', $t)->assertSessionHasNoErrors();
    ($this->act)($this->s->managerB, 'receive', $t)->assertSessionHasErrors('transfer');

    expect(($this->onHand)($this->s->a))->toBe(6)->and(($this->onHand)($this->s->b))->toBe(4);
});

it('shows a transfer to both branches and hides it from everyone else', function () {
    ($this->request)($this->s->managerB);
    $t = ($this->transfer)();
    $c = Branch::factory()->for($this->s->organization)->create(['code' => 'CCC', 'name' => 'Charlie']);
    $outsider = User::factory()->forBranch($c, 'Branch Manager')->create();

    foreach ([$this->s->managerA, $this->s->managerB, $this->s->owner] as $user) {
        $this->actingAs($user)->get(route('inventory.transfers.show', $t))->assertOk();
    }
    $this->actingAs($outsider)->get(route('inventory.transfers.show', $t))->assertNotFound();
    $this->post(route('inventory.transfers.approve', $t))->assertNotFound();
    $this->actingAs($outsider)->get(route('inventory.transfers.index'))->assertInertia(fn (Assert $page) => $page->where('transfers.total', 0));
});

it('shows the right actions on the transfer page', function () {
    ($this->request)($this->s->managerB);
    $t = ($this->transfer)();

    $this->actingAs($this->s->managerA)->get(route('inventory.transfers.show', $t))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('inventory/transfers/Show')
            ->where('can.decide', true)->where('can.release', false)->where('can.receive', false)->where('can.cancel', true)
            ->where('transfer.status', 'requested')->where('transfer.items.0.requested', 4));

    $this->actingAs($this->s->managerB)->get(route('inventory.transfers.show', $t))
        ->assertInertia(fn (Assert $page) => $page->where('can.decide', false)->where('can.cancel', true));

    ($this->act)($this->s->managerA, 'approve', $t);
    $this->actingAs($this->s->inventoryA)->get(route('inventory.transfers.show', $t))->assertInertia(fn (Assert $page) => $page->where('can.release', true));
    $this->actingAs($this->s->managerB)->get(route('inventory.transfers.show', $t))->assertInertia(fn (Assert $page) => $page->where('can.release', false));

    ($this->act)($this->s->inventoryA, 'release', $t);
    $this->actingAs($this->s->managerB)->get(route('inventory.transfers.show', $t))
        ->assertInertia(fn (Assert $page) => $page->where('can.receive', true)->where('can.cancel', false)->where('transfer.items.0.released', 4)->where('transfer.items.0.unit_cost', '100.0000'));
    $this->actingAs($this->s->inventoryA)->get(route('inventory.transfers.show', $t))->assertInertia(fn (Assert $page) => $page->where('can.receive', false));
});

it('lists unfinished transfers first and filters by status and direction', function () {
    ($this->request)($this->s->managerB);
    $first = ($this->transfer)();
    ($this->act)($this->s->managerB, 'cancel', $first);
    ($this->request)($this->s->managerB);                       // open, newer
    ($this->request)($this->s->managerA, null, $this->s->b, $this->s->a);   // B -> A, open

    $this->actingAs($this->s->managerA)->get(route('inventory.transfers.index'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('inventory/transfers/Index')
            ->where('transfers.total', 3)->where('transfers.data.2.status', 'cancelled'));

    $this->get(route('inventory.transfers.index', ['status' => 'cancelled']))->assertInertia(fn (Assert $page) => $page->where('transfers.total', 1));
    $this->get(route('inventory.transfers.index', ['direction' => 'outgoing']))->assertInertia(fn (Assert $page) => $page->where('transfers.total', 2));
    $this->get(route('inventory.transfers.index', ['direction' => 'incoming']))->assertInertia(fn (Assert $page) => $page->where('transfers.total', 1));
    $this->get(route('inventory.transfers.index', ['status' => 'bogus']))->assertSessionHasErrors('status');
});

it('tells the next person at each step', function () {
    $notes = fn (User $u) => DatabaseNotification::query()->where('notifiable_id', $u->id)->get();
    $kinds = fn (User $u) => $notes($u)->pluck('data.kind')->all();

    ($this->request)($this->s->managerB);
    $t = ($this->transfer)();
    expect($kinds($this->s->managerA))->toBe(['transfer.requested'])      // the sending branch's approver
        ->and($kinds($this->s->managerB))->toBe([])                       // not the person who asked
        ->and($kinds($this->s->inventoryA))->toBe([]);                    // no transfers.approve

    ($this->act)($this->s->managerA, 'approve', $t);
    expect($kinds($this->s->managerB))->toBe(['transfer.decided'])
        ->and($kinds($this->s->inventoryA))->toBe(['transfer.decided']);  // can release

    ($this->act)($this->s->inventoryA, 'release', $t);
    expect($kinds($this->s->managerB))->toEqualCanonicalizing(['transfer.decided', 'transfer.shipped'])
        ->and($kinds($this->inventoryB))->toBe(['transfer.shipped']);

    $item = $t->items->first();
    ($this->act)($this->s->managerB, 'receive', $t, ['received' => [$item->id => ['quantity' => 3, 'note' => 'Lost one']]]);
    expect($kinds($this->s->inventoryA))->toContain('transfer.received')   // sent it
        ->and($kinds($this->s->managerA))->toContain('transfer.received');   // approver told it was short

    $link = $notes($this->s->managerA)->first()->data;
    expect($link['transfer_id'])->toBe($t->id);
});

it('respects notification preferences and links to the transfer', function () {
    app(NotificationPreferences::class)->set($this->s->managerA, NotificationType::TransferRequested, null, false);

    ($this->request)($this->s->managerB);

    expect(DatabaseNotification::query()->where('notifiable_id', $this->s->managerA->id)->count())->toBe(0);

    ($this->request)($this->s->managerB);
    $t = ($this->transfer)();
    ($this->act)($this->s->managerA, 'approve', $t);
    $this->actingAs($this->s->managerB)->get(route('notifications.index'))->assertOk();
    expect(NotificationItem::make(DatabaseNotification::query()->where('notifiable_id', $this->s->managerB->id)->latest()->firstOrFail())['url'])
        ->toBe(route('inventory.transfers.show', $t, false));
});

it('tells approvers about a pending adjustment', function () {
    $this->actingAs($this->s->inventoryA)->post(route('inventory.adjustments.store'), [
        'branch_id' => $this->s->a->id, 'reason' => 'lost', 'notes' => 'Missing after stock take',
        'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
    ]);
    $adjustment = InventoryAdjustment::withoutGlobalScopes()->firstOrFail();

    $n = DatabaseNotification::query()->where('notifiable_id', $this->s->managerA->id)->firstOrFail();
    expect($n->data['kind'])->toBe('adjustment.pending')->and($n->data['adjustment_id'])->toBe($adjustment->id)
        ->and(NotificationItem::make($n)['url'])->toBe(route('inventory.adjustments.show', $adjustment, false));

    // Posted-at-once reasons need nobody's approval, so nobody is notified.
    DatabaseNotification::query()->delete();
    $this->post(route('inventory.adjustments.store'), ['branch_id' => $this->s->a->id, 'reason' => 'damaged', 'items' => [['product_id' => $this->product->id, 'quantity' => 1]]]);
    expect(DatabaseNotification::query()->count())->toBe(0);
});
