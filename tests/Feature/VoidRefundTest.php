<?php

use App\Enums\MovementType;
use App\Models\Customer;
use App\Models\InventoryMovement;
use App\Models\InventoryStock;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Refund;
use App\Models\RepairJob;
use App\Models\Transaction;
use App\Models\TransactionVoid;
use App\Models\User;
use App\Services\CashDrawerService;
use App\Services\InventoryService;
use App\Services\RepairBilling;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->s = scenario();
    $this->org = $this->s->organization->id;
    $this->screen = Product::factory()->create(['organization_id' => $this->org, 'name' => 'Galaxy screen', 'sku' => 'SCR-1', 'selling_price' => '250.00']);
    $this->customer = Customer::factory()->create(['organization_id' => $this->org]);
    app(InventoryService::class)->move($this->s->managerA, $this->s->a, $this->screen, MovementType::PurchaseReceipt, 10, $this->s->a, '100.00');
    $this->method = fn (string $code) => PaymentMethod::withoutGlobalScopes()->where('organization_id', $this->org)->where('code', $code)->firstOrFail();
    $this->drawers = app(CashDrawerService::class);
    $this->drawer = $this->drawers->open($this->s->cashierA, $this->s->a, '500.00');
    $this->onHand = fn () => (int) InventoryStock::withoutGlobalScopes()->where('product_id', $this->screen->id)->where('branch_id', $this->s->a->id)->value('quantity_on_hand');
    $this->managerOk = ['username' => $this->s->managerA->username, 'password' => 'password'];

    // Two screens at 250.00 = 500.00, paid in cash unless a test says otherwise.
    $this->sale = function (?array $payments = null, array $o = []) {
        $this->actingAs($this->s->cashierA)->post(route('pos.checkout'), [
            'branch_id' => $this->s->a->id, 'customer_id' => $this->customer->id,
            'items' => [['type' => 'product', 'id' => $this->screen->id, 'quantity' => 2]],
            'payments' => $payments ?? [['payment_method_id' => ($this->method)('cash')->id, 'amount' => '500.00']], ...$o,
        ])->assertSessionHasNoErrors();

        return Transaction::withoutGlobalScopes()->latest('id')->firstOrFail();
    };
    $this->void = fn (Transaction $t, array $o = [], $user = null) => $this->actingAs($user ?? $this->s->cashierA)->post(route('transactions.void', $t), [
        'reason' => 'Customer changed their mind', 'stock_disposition' => 'restock', 'authorizer' => $this->managerOk, ...$o,
    ]);
    $this->refund = fn (Transaction $t, array $o = [], $user = null) => $this->actingAs($user ?? $this->s->cashierA)->post(route('transactions.refund', $t), [
        'reason' => 'Wrong part', 'authorizer' => $this->managerOk, ...$o,
    ]);
});

it('voids a sale: money back from the drawer, goods back on the shelf, nothing deleted', function () {
    $t = ($this->sale)();
    expect(($this->onHand)())->toBe(8);

    ($this->void)($t)->assertSessionHasNoErrors();

    $t = $t->fresh();
    $void = TransactionVoid::withoutGlobalScopes()->sole();
    $refund = Refund::withoutGlobalScopes()->sole();
    expect($t->status)->toBe('voided')->and($t->balance)->toBe('0.00')->and($t->refunded_total)->toBe('500.00')
        ->and($void->reason)->toBe('Customer changed their mind')->and($void->voided_by)->toBe($this->s->cashierA->id)->and($void->authorized_by)->toBe($this->s->managerA->id)
        ->and($refund->amount)->toBe('500.00')->and($refund->transaction_void_id)->toBe($void->id)->and($refund->authorized_by)->toBe($this->s->managerA->id)
        ->and($refund->refund_number)->toContain('RF')->and($refund->cash_drawer_id)->toBe($this->drawer->id)
        ->and($t->payments->sole()->status)->toBe('reversed')->and($t->items)->toHaveCount(1)
        ->and(($this->onHand)())->toBe(10)
        // The drawer is back to what it opened with: 500 opening + 500 sale - 500 refund.
        ->and((string) $this->drawers->expected($this->drawer))->toBe('500.00');

    $back = InventoryMovement::withoutGlobalScopes()->where('movement_type', 'return_in')->sole();
    expect($back->quantity)->toBe(2)->and($back->unit_cost)->toBe('100.0000')->and($back->reference_id)->toBe($t->items->sole()->id);
    $this->assertDatabaseHas('audit_logs', ['event' => 'transaction.voided', 'auditable_id' => $t->id]);
    $this->artisan('inventory:reconcile')->assertSuccessful();
});

it('writes damaged goods off instead of restocking them, and keeps the trail', function () {
    $t = ($this->sale)();

    ($this->void)($t, ['stock_disposition' => 'damage'])->assertSessionHasNoErrors();

    expect(($this->onHand)())->toBe(8)->and(InventoryMovement::withoutGlobalScopes()->whereIn('movement_type', ['return_in', 'damaged'])->orderBy('id')->pluck('movement_type')->map->value->all())->toBe(['return_in', 'damaged']);
    $this->artisan('inventory:reconcile')->assertSuccessful();
});

it('hands each method back what it paid, including non-cash that needs no drawer', function () {
    $t = ($this->sale)([
        ['payment_method_id' => ($this->method)('cash')->id, 'amount' => '300.00'],
        ['payment_method_id' => ($this->method)('gcash')->id, 'amount' => '200.00', 'reference_no' => 'GC-1'],
    ]);

    ($this->void)($t)->assertSessionHasNoErrors();

    expect(Refund::withoutGlobalScopes()->orderBy('id')->get()->map(fn ($r) => $r->method->code.' '.$r->amount)->all())->toBe(['cash 300.00', 'gcash 200.00'])
        ->and(DB::table('cash_movements')->where('type', 'refund')->sum('amount'))->toEqual(300);
});

it('needs an approver who holds the permission and types a correct password', function () {
    $t = ($this->sale)();

    ($this->void)($t, ['authorizer' => ['username' => $this->s->managerA->username, 'password' => 'wrong']])->assertSessionHasErrors('authorization');
    ($this->void)($t, ['authorizer' => []])->assertSessionHasErrors('authorization');
    ($this->void)($t, ['authorizer' => ['username' => $this->s->cashierB->username, 'password' => 'password']])->assertSessionHasErrors('authorization');
    ($this->void)($t, ['authorizer' => ['username' => $this->s->managerB->username, 'password' => 'password']])->assertSessionHasErrors('authorization');
    ($this->void)($t, ['authorizer' => ['username' => 'nobody', 'password' => 'password']])->assertSessionHasErrors('authorization');
    expect($t->fresh()->status)->toBe('completed')->and(($this->onHand)())->toBe(8);

    // A manager voiding at their own screen confirms with their own password.
    // The manager hands the cash back from their own drawer.
    app(CashDrawerService::class)->open($this->s->managerA, $this->s->a, '500.00');
    $own = ($this->sale)();
    ($this->void)($own, ['authorizer' => ['password' => 'password']], $this->s->managerA)->assertSessionHasNoErrors();
    expect($own->fresh()->status)->toBe('voided')->and(TransactionVoid::withoutGlobalScopes()->first()->authorized_by)->toBe($this->s->managerA->id);
});

it('locks out repeated wrong approval attempts', function () {
    $t = ($this->sale)();
    $bad = ['authorizer' => ['username' => $this->s->managerA->username, 'password' => 'wrong']];

    foreach (range(1, 5) as $i) {
        ($this->void)($t, $bad)->assertSessionHasErrors('authorization');
    }
    // Even the right password is refused for a minute.
    ($this->void)($t)->assertSessionHasErrors('authorization');
    expect($t->fresh()->status)->toBe('completed');
    $this->assertDatabaseHas('audit_logs', ['event' => 'authorization.failed']);
});

it('refuses a void that needs cash the drawer cannot give, and keeps everything as it was', function () {
    $t = ($this->sale)();
    $this->drawers->close($this->s->cashierA, $this->drawer, '1000.00', null);

    ($this->void)($t)->assertSessionHasErrors('drawer');
    expect($t->fresh()->status)->toBe('completed')->and(($this->onHand)())->toBe(8)->and(Refund::withoutGlobalScopes()->count())->toBe(0)->and(TransactionVoid::withoutGlobalScopes()->count())->toBe(0);

    // A drawer that cannot cover the cash is refused too.
    $small = $this->drawers->open($this->s->cashierA, $this->s->a, '0.00');
    DB::table('cash_movements')->where('cash_drawer_id', $small->id)->count();
    ($this->void)($t)->assertSessionHasErrors('drawer');
});

it('cannot void twice, a repair, or something already refunded', function () {
    $t = ($this->sale)();
    ($this->void)($t)->assertSessionHasNoErrors();
    ($this->void)($t)->assertSessionHasErrors('reason');

    $partly = ($this->sale)();
    ($this->refund)($partly, ['items' => [$partly->items->sole()->id => ['quantity' => 1]]])->assertSessionHasNoErrors();
    ($this->void)($partly)->assertSessionHasErrors('reason');

    $job = RepairJob::factory()->create(['branch_id' => $this->s->a->id, 'received_by' => $this->s->cashierA->id, 'status_code' => 'in_progress', 'estimated_cost' => '300.00']);
    $repair = app(RepairBilling::class)->sync($job);
    ($this->void)($repair)->assertSessionHasErrors('reason');
});

it('refunds returned goods in parts, never more than were sold', function () {
    $t = ($this->sale)();
    $item = $t->items->sole();

    ($this->refund)($t, ['items' => [$item->id => ['quantity' => 1]]])->assertSessionHasNoErrors();

    $t = $t->fresh();
    $refund = Refund::withoutGlobalScopes()->sole();
    expect($refund->amount)->toBe('250.00')->and($t->refunded_total)->toBe('250.00')->and($t->returned_total)->toBe('250.00')->and($t->balance)->toBe('0.00')
        ->and($t->status)->toBe('completed')->and($refund->items->sole()->quantity)->toBe(1)->and($refund->items->sole()->amount)->toBe('250.00')
        ->and(($this->onHand)())->toBe(9)->and($t->payments->sole()->status)->toBe('posted')
        ->and((string) $this->drawers->expected($this->drawer))->toBe('750.00');

    ($this->refund)($t, ['items' => [$item->id => ['quantity' => 2]]])->assertSessionHasErrors("items.{$item->id}");
    ($this->refund)($t, ['items' => [$item->id => ['quantity' => 1]]])->assertSessionHasNoErrors();
    expect($t->fresh()->refunded_total)->toBe('500.00')->and(($this->onHand)())->toBe(10);
    ($this->refund)($t, ['items' => [$item->id => ['quantity' => 1]]])->assertSessionHasErrors("items.{$item->id}");

    $this->artisan('inventory:reconcile')->assertSuccessful();
});

it('splits the value of a line fairly when it does not divide evenly', function () {
    $this->actingAs($this->s->cashierA)->post(route('pos.checkout'), [
        'branch_id' => $this->s->a->id, 'customer_id' => $this->customer->id,
        'items' => [['type' => 'product', 'id' => $this->screen->id, 'quantity' => 3, 'discount' => ['mode' => 'amount', 'value' => '0.01']]],
        'payments' => [['payment_method_id' => ($this->method)('cash')->id, 'amount' => '749.99']],
    ])->assertSessionHasNoErrors();
    $t = Transaction::withoutGlobalScopes()->latest('id')->firstOrFail();
    $item = $t->items->sole();

    foreach ([1, 1, 1] as $unit) {
        ($this->refund)($t, ['items' => [$item->id => ['quantity' => $unit]]])->assertSessionHasNoErrors();
    }

    // Three returns add up to exactly what was paid, to the cent.
    expect(Refund::withoutGlobalScopes()->sum('amount'))->toEqual(749.99)->and($t->fresh()->refunded_total)->toBe('749.99');
});

it('hands money back to the payment it came from, newest first', function () {
    $t = ($this->sale)([
        ['payment_method_id' => ($this->method)('cash')->id, 'amount' => '300.00'],
        ['payment_method_id' => ($this->method)('gcash')->id, 'amount' => '200.00', 'reference_no' => 'GC-1'],
    ]);

    ($this->refund)($t, ['items' => [$t->items->sole()->id => ['quantity' => 1]]])->assertSessionHasNoErrors();

    expect(Refund::withoutGlobalScopes()->orderBy('id')->get()->map(fn ($r) => $r->method->code.' '.$r->amount)->all())->toBe(['gcash 200.00', 'cash 50.00']);
    expect(Refund::withoutGlobalScopes()->orderBy('id')->first()->items)->toHaveCount(1);
});

it('writes returned goods off when they are damaged', function () {
    $t = ($this->sale)();

    ($this->refund)($t, ['items' => [$t->items->sole()->id => ['quantity' => 1, 'disposition' => 'damage']]])->assertSessionHasNoErrors();

    expect(($this->onHand)())->toBe(8)->and(InventoryMovement::withoutGlobalScopes()->where('movement_type', 'damaged')->sole()->quantity)->toBe(-1);
    $this->artisan('inventory:reconcile')->assertSuccessful();
});

it('has no money to hand back for goods that were never paid for', function () {
    $t = ($this->sale)([]);

    ($this->refund)($t, ['items' => [$t->items->sole()->id => ['quantity' => 1]]])->assertSessionHasErrors('items');
    expect($t->fresh()->returned_total)->toBe('0.00')->and(($this->onHand)())->toBe(8);
});

it('refunds money paid beyond the total on a repair, and never more than that', function () {
    $job = RepairJob::factory()->create(['branch_id' => $this->s->a->id, 'received_by' => $this->s->cashierA->id, 'status_code' => 'in_progress', 'estimated_cost' => '1000.00']);
    app(RepairBilling::class)->takePayment($this->s->managerA, $job, ($this->method)('gcash'), '1000.00', null, 'GC-9');
    // The final bill comes to less than the estimate that was paid.
    $this->actingAs($this->s->managerA)->post(route('repairs.charges.store', $job), ['kind' => 'additional', 'description' => 'Labor', 'amount' => '400.00']);
    $t = Transaction::withoutGlobalScopes()->where('repair_job_id', $job->id)->firstOrFail();
    expect($t->overpaid()->toString())->toBe('600.00');

    ($this->refund)($t, ['overpayment' => '600.01'])->assertSessionHasErrors('overpayment');
    ($this->refund)($t, ['overpayment' => '600.00'], $this->s->managerA)->assertSessionHasNoErrors();

    $t = $t->fresh();
    expect($t->refunded_total)->toBe('600.00')->and($t->balance)->toBe('0.00')->and($t->overpaid()->toString())->toBe('0.00')->and($job->fresh()->down_payment)->toBe('400.00')
        ->and(Refund::withoutGlobalScopes()->sole()->method->code)->toBe('gcash');
    ($this->refund)($t, ['overpayment' => '1.00'])->assertSessionHasErrors('overpayment');
});

it('lets a cancelled repair be refunded and then cancelled', function () {
    $job = RepairJob::factory()->create(['branch_id' => $this->s->a->id, 'received_by' => $this->s->cashierA->id, 'status_code' => 'in_progress', 'estimated_cost' => '500.00', 'technician_id' => $this->s->technicianA->id]);
    app(RepairBilling::class)->takePayment($this->s->managerA, $job, ($this->method)('gcash'), '200.00', null, 'GC-9');
    $cancel = fn () => $this->actingAs($this->s->managerA)->patch(route('repairs.status', $job), ['status' => 'cancelled', 'from' => 'in_progress', 'remarks' => 'Customer withdrew']);

    $cancel()->assertSessionHasErrors('status');
    // The estimate is the bill, so nothing is overpaid yet. The bill has to shrink to nothing first.
    $t = Transaction::withoutGlobalScopes()->where('repair_job_id', $job->id)->firstOrFail();
    $job->forceFill(['estimated_cost' => '0.00'])->save();
    app(RepairBilling::class)->sync($job->fresh());
    ($this->refund)($t->fresh(), ['overpayment' => '200.00'], $this->s->managerA)->assertSessionHasNoErrors();
    $cancel()->assertSessionHasNoErrors();

    expect($job->fresh()->status_code)->toBe('cancelled')->and($t->fresh()->status)->toBe('voided');
});

it('keeps the drawer honest when cash is refunded', function () {
    $t = ($this->sale)();
    $this->drawers->close($this->s->cashierA, $this->drawer, '1000.00', null);
    $this->drawers->open($this->s->cashierA, $this->s->a, '0.00');

    ($this->refund)($t, ['items' => [$t->items->sole()->id => ['quantity' => 1]]])->assertSessionHasErrors('drawer');
    expect(Refund::withoutGlobalScopes()->count())->toBe(0)->and($t->fresh()->returned_total)->toBe('0.00')->and(($this->onHand)())->toBe(8);
});

it('keeps other branches and unrelated cashiers out', function () {
    $t = ($this->sale)();

    ($this->void)($t, [], $this->s->managerB)->assertNotFound();
    ($this->refund)($t, [], $this->s->cashierB)->assertNotFound();
    ($this->void)($t, [], $this->s->technicianA)->assertForbidden();
    ($this->refund)($t, [], $this->s->inventoryA)->assertForbidden();

    $other = User::factory()->create(['organization_id' => $this->org]);
    $other->assignRole('Cashier');
    $other->branches()->attach($this->s->a->id);
    ($this->void)($t, [], $other)->assertNotFound();
    expect($t->fresh()->status)->toBe('completed');
});

it('validates the reason and the choices', function () {
    $t = ($this->sale)();

    ($this->void)($t, ['reason' => ''])->assertSessionHasErrors('reason');
    ($this->void)($t, ['stock_disposition' => 'sell'])->assertSessionHasErrors('stock_disposition');
    ($this->refund)($t, ['reason' => ''])->assertSessionHasErrors('reason');
    ($this->refund)($t, [])->assertSessionHasErrors('items');
    ($this->refund)($t, ['items' => [99999 => ['quantity' => 1]]])->assertSessionHasErrors('items');
    ($this->refund)($t, ['overpayment' => '0'])->assertSessionHasErrors('overpayment');
});

it('shows what may be done with a transaction on its page', function () {
    $t = ($this->sale)();

    $this->actingAs($this->s->cashierA)->get(route('transactions.show', $t))->assertInertia(fn (Assert $page) => $page
        ->where('can.void', true)->where('can.refund', true)->where('can.selfVoid', false)->where('can.selfRefund', false)->where('transaction.items.0.returnable', 2));
    $this->actingAs($this->s->managerA)->get(route('transactions.show', $t))->assertInertia(fn (Assert $page) => $page->where('can.selfVoid', true)->where('can.selfRefund', true));

    ($this->refund)($t, ['items' => [$t->items->sole()->id => ['quantity' => 1]]]);
    $this->actingAs($this->s->cashierA)->get(route('transactions.show', $t))->assertInertia(fn (Assert $page) => $page
        ->where('can.void', false)->where('can.refund', true)->where('transaction.items.0.returnable', 1)->has('transaction.refunds', 1)->where('transaction.returned_total', '250.00'));

    ($this->void)(($this->sale)());
    $voided = Transaction::withoutGlobalScopes()->where('status', 'voided')->firstOrFail();
    $this->get(route('transactions.show', $voided))->assertInertia(fn (Assert $page) => $page->where('can.void', false)->where('can.refund', false)->has('transaction.void'));
});
