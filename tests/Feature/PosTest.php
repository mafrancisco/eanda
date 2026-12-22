<?php

use App\Enums\MovementType;
use App\Models\Customer;
use App\Models\InventoryStock;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Service;
use App\Models\Transaction;
use App\Services\CashDrawerService;
use App\Services\InventoryService;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->s = scenario();
    $this->org = $this->s->organization->id;
    $this->screen = Product::factory()->create(['organization_id' => $this->org, 'name' => 'Galaxy screen', 'sku' => 'SCR-1', 'barcode' => '4800000000017', 'selling_price' => '250.00', 'is_service_part' => true]);
    $this->service = Service::factory()->create(['organization_id' => $this->org, 'code' => 'SRV-9', 'name' => 'Screen replacement', 'standard_price' => '300.00', 'is_active' => true]);
    $this->customer = Customer::factory()->create(['organization_id' => $this->org, 'full_name' => 'Maria Santos']);
    app(InventoryService::class)->move($this->s->managerA, $this->s->a, $this->screen, MovementType::PurchaseReceipt, 10, $this->s->a, '100.00');
    $this->method = fn (string $code) => PaymentMethod::withoutGlobalScopes()->where('organization_id', $this->org)->where('code', $code)->firstOrFail();
    $this->cart = fn (array $o = []) => [
        'branch_id' => $this->s->a->id,
        'items' => [['type' => 'product', 'id' => $this->screen->id, 'quantity' => 2]],
        'payments' => [['payment_method_id' => ($this->method)('cash')->id, 'amount' => '500.00']],
        ...$o,
    ];
    $this->drawer = fn () => app(CashDrawerService::class)->open($this->s->cashierA, $this->s->a, '1000.00');
});

it('shows the point of sale to cashiers and managers with what they may do', function () {
    $this->actingAs($this->s->cashierA)->get(route('pos.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('pos/Index')->where('branch.id', $this->s->a->id)->where('drawer', null)->has('methods', 4)
        ->where('sales.discount_limit', '10.00')->where('can.discount', true)->where('can.overrideLimit', false)->where('can.overridePrice', false)->where('can.openDrawer', true));

    ($this->drawer)();
    $this->get(route('pos.index'))->assertInertia(fn (Assert $page) => $page->where('drawer.opening_balance', '1000.00'));

    $this->actingAs($this->s->managerA)->get(route('pos.index'))->assertInertia(fn (Assert $page) => $page->where('can.overrideLimit', true)->where('can.overridePrice', true)->where('can.allowNegative', true));
});

it('keeps the point of sale from staff who do not sell', function () {
    foreach ([$this->s->technicianA, $this->s->inventoryA] as $user) {
        $this->actingAs($user)->get(route('pos.index'))->assertForbidden();
        $this->get(route('pos.search', ['q' => 'a']))->assertForbidden();
        $this->post(route('pos.quote'), ['branch_id' => $this->s->a->id, 'items' => []])->assertForbidden();
        $this->post(route('pos.checkout'), ($this->cart)())->assertForbidden();
        $this->get(route('transactions.index'))->assertForbidden();
    }
    auth()->logout();
    $this->get(route('pos.index'))->assertRedirect();
});

it('searches products, services and packages, and flags an exact scan', function () {
    $this->actingAs($this->s->cashierA);

    $barcode = $this->getJson(route('pos.search', ['q' => '4800000000017']))->assertOk()->json('results');
    expect($barcode)->toHaveCount(1)->and($barcode[0])->toMatchArray(['type' => 'product', 'id' => $this->screen->id, 'price' => '250.00', 'on_hand' => 10, 'exact' => true]);

    expect($this->getJson(route('pos.search', ['q' => 'scr-1']))->json('results.0.exact'))->toBeTrue();

    $screen = $this->getJson(route('pos.search', ['q' => 'screen']))->json('results');
    expect(collect($screen)->pluck('type')->all())->toContain('product', 'service')->and(collect($screen)->pluck('exact')->contains(true))->toBeFalse();
    expect($this->getJson(route('pos.search', ['q' => 'SRV-9']))->json('results.0'))->toMatchArray(['type' => 'service', 'price' => '300.00', 'exact' => true]);
});

it('hides inactive items and other organizations from the search', function () {
    Product::factory()->create(['organization_id' => $this->org, 'name' => 'Retired screen', 'is_active' => false]);
    Product::factory()->create(['name' => 'Rival screen']);

    $names = collect($this->actingAs($this->s->cashierA)->getJson(route('pos.search', ['q' => 'screen']))->json('results'))->pluck('name');

    expect($names->all())->not->toContain('Retired screen', 'Rival screen')->and($names->all())->toContain('Galaxy screen');
});

it('finds customers by name, code or phone', function () {
    $this->actingAs($this->s->cashierA);

    expect($this->getJson(route('pos.customers', ['q' => 'Maria']))->json('customers.0.id'))->toBe($this->customer->id)
        ->and($this->getJson(route('pos.customers', ['q' => $this->customer->customer_code]))->json('customers.0.id'))->toBe($this->customer->id)
        ->and($this->getJson(route('pos.customers', ['q' => 'M']))->status())->toBe(422);
    Customer::factory()->create(['full_name' => 'Maria Rival']);
    expect($this->getJson(route('pos.customers', ['q' => 'Maria']))->json('customers'))->toHaveCount(1);
});

it('quotes a cart without saving anything', function () {
    $this->actingAs($this->s->cashierA);

    $this->postJson(route('pos.quote'), ['branch_id' => $this->s->a->id, 'items' => [['type' => 'product', 'id' => $this->screen->id, 'quantity' => 2]], 'discount' => ['mode' => 'percent', 'value' => '10']])
        ->assertOk()->assertJsonPath('subtotal', '500.00')->assertJsonPath('discount_total', '50.00')->assertJsonPath('grand_total', '450.00')
        ->assertJsonPath('discount_percent', '10.00')->assertJsonPath('needs_approval', false)->assertJsonPath('lines.0.line_total', '450.00');
    $this->postJson(route('pos.quote'), ['branch_id' => $this->s->a->id, 'items' => []])->assertOk()->assertJsonPath('grand_total', '0.00');

    expect(Transaction::withoutGlobalScopes()->count())->toBe(0)
        ->and((int) InventoryStock::withoutGlobalScopes()->where('product_id', $this->screen->id)->value('quantity_on_hand'))->toBe(10);
});

it('asks for approval when a cashier discounts past the limit, and not a manager', function () {
    $body = ['branch_id' => $this->s->a->id, 'items' => [['type' => 'product', 'id' => $this->screen->id, 'quantity' => 1]], 'discount' => ['mode' => 'percent', 'value' => '25']];

    $this->actingAs($this->s->cashierA)->postJson(route('pos.quote'), $body)->assertJsonPath('needs_approval', true)->assertJsonPath('needs_reason', true);
    $this->actingAs($this->s->managerA)->postJson(route('pos.quote'), $body)->assertJsonPath('needs_approval', false)->assertJsonPath('needs_reason', false);

    // A changed price needs a reason but not an approval.
    $repriced = ['branch_id' => $this->s->a->id, 'items' => [['type' => 'product', 'id' => $this->screen->id, 'quantity' => 1, 'unit_price' => '200.00']]];
    $this->postJson(route('pos.quote'), $repriced)->assertJsonPath('needs_approval', false)->assertJsonPath('needs_reason', true)->assertJsonPath('grand_total', '200.00');
});

it('refuses to quote an item that is not for sale, a price the cashier may not change, or another branch', function () {
    $this->actingAs($this->s->cashierA);

    $this->postJson(route('pos.quote'), ['branch_id' => $this->s->a->id, 'items' => [['type' => 'product', 'id' => Product::factory()->create()->id, 'quantity' => 1]]])->assertStatus(422)->assertJsonValidationErrors('items.0.id');
    $this->postJson(route('pos.quote'), ['branch_id' => $this->s->a->id, 'items' => [['type' => 'product', 'id' => $this->screen->id, 'quantity' => 1, 'unit_price' => '1.00']]])->assertStatus(422)->assertJsonValidationErrors('items.0.unit_price');
    $this->postJson(route('pos.quote'), ['branch_id' => $this->s->b->id, 'items' => []])->assertForbidden();
    $this->postJson(route('pos.quote'), ['branch_id' => $this->s->a->id, 'items' => [['type' => 'product', 'id' => $this->screen->id, 'quantity' => 0]]])->assertStatus(422)->assertJsonValidationErrors('items.0.quantity');
});

it('completes a sale over HTTP and shows its receipt page', function () {
    ($this->drawer)();

    $response = $this->actingAs($this->s->cashierA)->post(route('pos.checkout'), ($this->cart)(['customer_id' => $this->customer->id]));

    $t = Transaction::withoutGlobalScopes()->sole();
    $response->assertRedirect(route('transactions.show', $t))->assertSessionHasNoErrors();
    expect($t->grand_total)->toBe('500.00')->and($t->customer_id)->toBe($this->customer->id)->and($t->balance)->toBe('0.00')
        ->and((int) InventoryStock::withoutGlobalScopes()->where('product_id', $this->screen->id)->value('quantity_on_hand'))->toBe(8);

    $this->get(route('transactions.show', $t))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('transactions/Show')->where('transaction.status', 'completed')->where('transaction.grand_total', '500.00')->has('transaction.items', 1)->has('transaction.payments', 1)
        ->where('transaction.customer.full_name', 'Maria Santos')->where('transaction.void', null));
});

it('reports checkout problems against the field they belong to', function () {
    $this->actingAs($this->s->cashierA);

    // No drawer yet, so the cash payment is refused and nothing is kept.
    $this->post(route('pos.checkout'), ($this->cart)())->assertSessionHasErrors('payments.0.amount');
    ($this->drawer)();
    $this->post(route('pos.checkout'), ($this->cart)(['items' => [['type' => 'product', 'id' => $this->screen->id, 'quantity' => 11]], 'customer_id' => $this->customer->id, 'payments' => []]))->assertSessionHasErrors('items');
    $this->post(route('pos.checkout'), ($this->cart)(['payments' => [['payment_method_id' => ($this->method)('gcash')->id, 'amount' => '500.00']]]))->assertSessionHasErrors('payments.0.amount');
    $this->post(route('pos.checkout'), ($this->cart)(['discount' => ['mode' => 'percent', 'value' => '30'], 'payments' => []]))->assertSessionHasErrors('reason');
    $this->post(route('pos.checkout'), ($this->cart)(['branch_id' => $this->s->b->id]))->assertSessionHasErrors('branch_id');
    $this->post(route('pos.checkout'), ($this->cart)(['customer_id' => Customer::factory()->create()->id]))->assertSessionHasErrors('customer_id');
    $this->post(route('pos.checkout'), ($this->cart)(['payments' => [['payment_method_id' => 99999, 'amount' => '500.00']]]))->assertSessionHasErrors('payments.0.payment_method_id');

    expect(Transaction::withoutGlobalScopes()->count())->toBe(0);
});

it('takes a manager approval for a big discount through the form', function () {
    ($this->drawer)();
    $big = ($this->cart)(['discount' => ['mode' => 'percent', 'value' => '30'], 'reason' => 'Damaged box', 'payments' => [['payment_method_id' => ($this->method)('cash')->id, 'amount' => '350.00']]]);

    $this->actingAs($this->s->cashierA)->post(route('pos.checkout'), [...$big, 'authorizer' => ['username' => $this->s->managerA->username, 'password' => 'nope']])->assertSessionHasErrors('authorizer');
    $this->post(route('pos.checkout'), [...$big, 'authorizer' => ['username' => $this->s->managerA->username, 'password' => 'password']])->assertSessionHasNoErrors();

    expect(Transaction::withoutGlobalScopes()->sole()->discount_authorized_by)->toBe($this->s->managerA->id);
});

it('lets cashiers see only their own transactions and managers see the branch', function () {
    ($this->drawer)();
    app(CashDrawerService::class)->open($this->s->managerA, $this->s->a, '0.00');
    $this->actingAs($this->s->cashierA)->post(route('pos.checkout'), ($this->cart)());
    $mine = Transaction::withoutGlobalScopes()->latest('id')->firstOrFail();
    $this->actingAs($this->s->managerA)->post(route('pos.checkout'), ($this->cart)());
    $theirs = Transaction::withoutGlobalScopes()->latest('id')->firstOrFail();

    $this->actingAs($this->s->cashierA)->get(route('transactions.index'))->assertInertia(fn (Assert $page) => $page->where('transactions.total', 1)->where('seesAll', false)->where('transactions.data.0.id', $mine->id));
    $this->get(route('transactions.show', $theirs))->assertNotFound();
    $this->get(route('transactions.show', $mine))->assertOk();

    $this->actingAs($this->s->managerA)->get(route('transactions.index'))->assertInertia(fn (Assert $page) => $page->where('transactions.total', 2)->where('seesAll', true));
    $this->get(route('transactions.show', $mine))->assertOk();

    // Another branch and another organization never see them.
    $this->actingAs($this->s->managerB)->get(route('transactions.show', $mine))->assertNotFound();
    $this->get(route('transactions.index'))->assertInertia(fn (Assert $page) => $page->where('transactions.total', 0));
});

it('filters transactions by number, customer, status and payment', function () {
    ($this->drawer)();
    $this->actingAs($this->s->cashierA)->post(route('pos.checkout'), ($this->cart)(['customer_id' => $this->customer->id, 'payments' => [['payment_method_id' => ($this->method)('cash')->id, 'amount' => '100.00']]]));
    $this->post(route('pos.checkout'), ($this->cart)());
    $first = Transaction::withoutGlobalScopes()->orderBy('id')->firstOrFail();

    $count = fn (array $q) => $this->get(route('transactions.index', $q))->viewData('page')['props']['transactions']['total'];
    expect($count([]))->toBe(2)->and($count(['search' => $first->transaction_number]))->toBe(1)->and($count(['search' => 'Maria']))->toBe(1)
        ->and($count(['payment' => 'partial']))->toBe(1)->and($count(['payment' => 'paid']))->toBe(1)->and($count(['payment' => 'unpaid']))->toBe(0)
        ->and($count(['status' => 'voided']))->toBe(0)->and($count(['from' => now()->addDay()->toDateString()]))->toBe(0)->and($count(['to' => now()->toDateString()]))->toBe(2);
});

it('opens a drawer from the point of sale for those who may', function () {
    $this->actingAs($this->s->cashierA)->post(route('cash-drawer.open'), ['branch_id' => $this->s->a->id, 'opening_balance' => '250.00'])->assertSessionHasNoErrors();
    expect(app(CashDrawerService::class)->openFor($this->s->cashierA, $this->s->a->id)?->opening_balance)->toBe('250.00');

    $this->post(route('cash-drawer.open'), ['branch_id' => $this->s->a->id, 'opening_balance' => '10.00'])->assertSessionHasErrors('opening_balance');
    $this->post(route('cash-drawer.open'), ['branch_id' => $this->s->a->id, 'opening_balance' => '-1'])->assertSessionHasErrors('opening_balance');
    $this->actingAs($this->s->technicianA)->post(route('cash-drawer.open'), ['branch_id' => $this->s->a->id, 'opening_balance' => '0'])->assertForbidden();
});
