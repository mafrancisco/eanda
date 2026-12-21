<?php

use App\Enums\MovementType;
use App\Models\Customer;
use App\Models\InventoryMovement;
use App\Models\InventoryStock;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Service;
use App\Models\ServicePackage;
use App\Models\ServicePackageItem;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CashDrawerService;
use App\Services\InventoryService;
use App\Services\SettingsService;
use App\Services\TransactionService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    $this->s = scenario();
    $this->org = $this->s->organization->id;
    $this->screen = Product::factory()->create(['organization_id' => $this->org, 'name' => 'Galaxy screen', 'sku' => 'SCR-1', 'selling_price' => '250.00', 'is_service_part' => true]);
    $this->cable = Product::factory()->create(['organization_id' => $this->org, 'name' => 'USB cable', 'sku' => 'CAB-1', 'selling_price' => '50.00', 'is_service_part' => false]);
    $this->service = Service::factory()->create(['organization_id' => $this->org, 'standard_price' => '300.00', 'is_active' => true]);
    $this->customer = Customer::factory()->create(['organization_id' => $this->org]);
    $this->method = fn (string $code) => PaymentMethod::withoutGlobalScopes()->where('organization_id', $this->org)->where('code', $code)->firstOrFail();

    $inventory = app(InventoryService::class);
    $inventory->move($this->s->managerA, $this->s->a, $this->screen, MovementType::PurchaseReceipt, 10, $this->s->a, '100.00');
    $inventory->move($this->s->managerA, $this->s->a, $this->cable, MovementType::PurchaseReceipt, 20, $this->s->a, '10.00');

    $this->onHand = fn (Product $p) => (int) InventoryStock::withoutGlobalScopes()->where('branch_id', $this->s->a->id)->where('product_id', $p->id)->value('quantity_on_hand');
    $this->openDrawer = fn (?User $user = null) => app(CashDrawerService::class)->open($user ?? $this->s->cashierA, $this->s->a, '1000.00');
    $this->cart = fn (array $o = []) => [
        'items' => [['type' => 'product', 'id' => $this->screen->id, 'quantity' => 2]],
        'payments' => [['payment_method_id' => ($this->method)('cash')->id, 'amount' => '500.00', 'tendered' => '600.00']],
        ...$o,
    ];
    $this->sell = fn (array $cart, ?User $user = null) => app(TransactionService::class)->checkout(test()->actingAs($user ?? $this->s->cashierA)->app['auth']->user(), $this->s->a, $cart);
});

it('rings up a product sale: totals, stock, cost, payment, change and the cash ledger', function () {
    $drawer = ($this->openDrawer)();

    $t = ($this->sell)(($this->cart)());

    expect($t->transaction_number)->toContain('TX')->and($t->status)->toBe(Transaction::COMPLETED)->and($t->type)->toBe('parts_sale')
        ->and($t->cashier_id)->toBe($this->s->cashierA->id)->and($t->branch_id)->toBe($this->s->a->id)->and($t->cash_drawer_id)->toBe($drawer->id)
        ->and($t->subtotal)->toBe('500.00')->and($t->grand_total)->toBe('500.00')->and($t->amount_paid)->toBe('500.00')->and($t->balance)->toBe('0.00')
        ->and($t->total_cost)->toBe('200.00')
        ->and($t->business_snapshot['name'])->toBe($this->s->organization->name)->and($t->branch_snapshot['code'])->toBe($this->s->a->code)
        ->and(($this->onHand)($this->screen))->toBe(8);

    $item = $t->items->sole();
    $movement = InventoryMovement::withoutGlobalScopes()->where('movement_type', 'sale')->sole();
    expect($item->quantity)->toBe(2)->and($item->unit_price)->toBe('250.00')->and($item->unit_cost)->toBe('100.0000')->and($item->sku_snapshot)->toBe('SCR-1')
        ->and($item->inventory_movement_id)->toBe($movement->id)->and($movement->quantity)->toBe(-2)
        ->and($movement->reference_type)->toBe($item::class)->and($movement->reference_id)->toBe($item->id);

    $payment = $t->payments->sole();
    expect($payment->payment_number)->toContain('PY')->and($payment->amount)->toBe('500.00')->and($payment->tendered)->toBe('600.00')->and($payment->change_given)->toBe('100.00')
        ->and($payment->cash_drawer_id)->toBe($drawer->id)->and($payment->received_by)->toBe($this->s->cashierA->id);
    // The drawer holds what was kept, not what was handed over: 1,000 opening + 500 sale.
    expect((string) app(CashDrawerService::class)->expected($drawer))->toBe('1500.00');
    $this->assertDatabaseHas('audit_logs', ['event' => 'transaction.completed', 'auditable_id' => $t->id]);
    $this->assertDatabaseHas('audit_logs', ['event' => 'payment.posted', 'auditable_id' => $payment->id]);
});

it('rings up services and charges without touching stock, and names the type', function () {
    ($this->openDrawer)();

    $t = ($this->sell)(($this->cart)([
        'items' => [['type' => 'service', 'id' => $this->service->id, 'quantity' => 1], ['type' => 'charge', 'description' => 'Rush fee', 'quantity' => 1, 'unit_price' => '75.00']],
        'payments' => [['payment_method_id' => ($this->method)('cash')->id, 'amount' => '375.00']],
    ]));

    expect($t->type)->toBe('service')->and($t->grand_total)->toBe('375.00')->and($t->total_cost)->toBe('0.00')
        ->and($t->items->pluck('unit_cost')->filter()->all())->toBe([])
        ->and(InventoryMovement::withoutGlobalScopes()->where('movement_type', 'sale')->count())->toBe(0);
});

it('works out the type from what was sold', function () {
    $type = fn (array $items) => ($this->sell)(['items' => $items, 'customer_id' => $this->customer->id, 'payments' => []])->type;

    expect($type([['type' => 'product', 'id' => $this->cable->id, 'quantity' => 1]]))->toBe('accessories_sale')
        ->and($type([['type' => 'product', 'id' => $this->screen->id, 'quantity' => 1]]))->toBe('parts_sale')
        ->and($type([['type' => 'product', 'id' => $this->cable->id, 'quantity' => 1], ['type' => 'service', 'id' => $this->service->id, 'quantity' => 1]]))->toBe('accessories_sale')
        ->and($type([['type' => 'charge', 'description' => 'Courier', 'quantity' => 1, 'unit_price' => '40.00']]))->toBe('misc');
});

it('refuses cash when the cashier has no open drawer, and keeps nothing', function () {
    expect(fn () => ($this->sell)(($this->cart)()))->toThrow(ValidationException::class, 'Open your cash drawer');

    expect(Transaction::withoutGlobalScopes()->count())->toBe(0)->and(Payment::withoutGlobalScopes()->count())->toBe(0)
        ->and(($this->onHand)($this->screen))->toBe(10)
        ->and(InventoryMovement::withoutGlobalScopes()->where('movement_type', 'sale')->count())->toBe(0);
});

it('takes non-cash payments without a drawer, and needs the reference number', function () {
    $gcash = ($this->method)('gcash');

    expect(fn () => ($this->sell)(($this->cart)(['payments' => [['payment_method_id' => $gcash->id, 'amount' => '500.00']]])))
        ->toThrow(ValidationException::class, 'reference');

    $t = ($this->sell)(($this->cart)(['payments' => [['payment_method_id' => $gcash->id, 'amount' => '500.00', 'reference_no' => 'GC-778']]]));

    expect($t->balance)->toBe('0.00')->and($t->payments->sole())->toMatchArray(['reference_no' => 'GC-778', 'cash_drawer_id' => null, 'tendered' => null])
        ->and(DB::table('cash_movements')->count())->toBe(0);
});

it('splits a payment across methods and puts only the cash in the drawer', function () {
    $drawer = ($this->openDrawer)();

    $t = ($this->sell)(($this->cart)(['payments' => [
        ['payment_method_id' => ($this->method)('cash')->id, 'amount' => '200.00'],
        ['payment_method_id' => ($this->method)('gcash')->id, 'amount' => '300.00', 'reference_no' => 'GC-1'],
    ]]));

    expect($t->payments)->toHaveCount(2)->and($t->amount_paid)->toBe('500.00')->and($t->balance)->toBe('0.00')
        ->and((string) app(CashDrawerService::class)->expected($drawer))->toBe('1200.00');
});

it('refuses cash short of the amount, and paying more than is owed', function () {
    ($this->openDrawer)();

    expect(fn () => ($this->sell)(($this->cart)(['payments' => [['payment_method_id' => ($this->method)('cash')->id, 'amount' => '500.00', 'tendered' => '400.00']]])))
        ->toThrow(ValidationException::class, 'less than the amount')
        ->and(fn () => ($this->sell)(($this->cart)(['payments' => [['payment_method_id' => ($this->method)('cash')->id, 'amount' => '500.01']]])))
        ->toThrow(ValidationException::class, 'more than');

    expect(Transaction::withoutGlobalScopes()->count())->toBe(0)->and(($this->onHand)($this->screen))->toBe(10);
});

it('needs a customer for a part payment unless the shop allows it', function () {
    ($this->openDrawer)();
    $half = ['payments' => [['payment_method_id' => ($this->method)('cash')->id, 'amount' => '200.00']]];

    expect(fn () => ($this->sell)(($this->cart)($half)))->toThrow(ValidationException::class, 'paid in full');

    $t = ($this->sell)(($this->cart)([...$half, 'customer_id' => $this->customer->id]));
    expect($t->amount_paid)->toBe('200.00')->and($t->balance)->toBe('300.00')->and($t->customer_id)->toBe($this->customer->id)
        ->and($t->customer_snapshot['full_name'])->toBe($this->customer->full_name);

    app(SettingsService::class)->update($this->s->organization, 'sales', ['allow_walk_in_partial_payment' => true]);
    expect(($this->sell)(($this->cart)($half))->balance)->toBe('300.00');
});

it('lets a customer take goods on account with no payment at all', function () {
    $t = ($this->sell)(($this->cart)(['payments' => [], 'customer_id' => $this->customer->id]));

    expect($t->amount_paid)->toBe('0.00')->and($t->balance)->toBe('500.00')->and($t->payments)->toHaveCount(0)->and(($this->onHand)($this->screen))->toBe(8);
});

it('adds tax from settings on top or inside the price', function () {
    ($this->openDrawer)();
    app(SettingsService::class)->update($this->s->organization, 'sales', ['tax_rate' => '12.00', 'prices_tax_inclusive' => false]);

    $t = ($this->sell)(($this->cart)(['payments' => [['payment_method_id' => ($this->method)('cash')->id, 'amount' => '560.00']]]));
    expect($t->subtotal)->toBe('500.00')->and($t->tax_total)->toBe('60.00')->and($t->grand_total)->toBe('560.00')->and($t->items->sole()->tax_rate)->toBe('12.00');

    app(SettingsService::class)->update($this->s->organization, 'sales', ['prices_tax_inclusive' => true]);
    $t = ($this->sell)(($this->cart)());
    expect($t->grand_total)->toBe('500.00')->and($t->tax_total)->toBe('53.57');
});

it('lets a cashier discount up to the limit and asks a manager above it', function () {
    ($this->openDrawer)();
    $tenPercent = ['mode' => 'percent', 'value' => '10'];
    $pay = fn (string $amount) => ['payments' => [['payment_method_id' => ($this->method)('cash')->id, 'amount' => $amount]]];

    $t = ($this->sell)(($this->cart)(['discount' => $tenPercent, ...$pay('450.00')]));
    expect($t->discount_total)->toBe('50.00')->and($t->grand_total)->toBe('450.00')->and($t->discount_authorized_by)->toBeNull();

    // 20% is over the 10% limit: it needs a reason and a manager's password.
    $twenty = ['discount' => ['mode' => 'percent', 'value' => '20'], ...$pay('400.00')];
    expect(fn () => ($this->sell)(($this->cart)($twenty)))->toThrow(ValidationException::class, 'reason');
    expect(fn () => ($this->sell)(($this->cart)([...$twenty, 'reason' => 'Loyal customer'])))->toThrow(ValidationException::class, 'not accepted');
    expect(fn () => ($this->sell)(($this->cart)([...$twenty, 'reason' => 'Loyal customer', 'authorizer' => ['username' => $this->s->managerA->username, 'password' => 'wrong']])))
        ->toThrow(ValidationException::class, 'not accepted');
    // A cashier cannot approve another cashier's discount.
    expect(fn () => ($this->sell)(($this->cart)([...$twenty, 'reason' => 'Loyal customer', 'authorizer' => ['username' => $this->s->cashierB->username, 'password' => 'password']])))
        ->toThrow(ValidationException::class, 'not accepted');

    $t = ($this->sell)(($this->cart)([...$twenty, 'reason' => 'Loyal customer', 'authorizer' => ['username' => $this->s->managerA->username, 'password' => 'password']]));
    expect($t->discount_total)->toBe('100.00')->and($t->discount_authorized_by)->toBe($this->s->managerA->id)->and($t->discount_reason)->toBe('Loyal customer');
    expect(Transaction::withoutGlobalScopes()->count())->toBe(2);
});

it('lets a manager discount past the cashier limit without anyone else', function () {
    app(CashDrawerService::class)->open($this->s->managerA, $this->s->a, '0.00');

    $t = ($this->sell)(($this->cart)(['discount' => ['mode' => 'percent', 'value' => '30'], 'payments' => [['payment_method_id' => ($this->method)('cash')->id, 'amount' => '350.00']]]), $this->s->managerA);

    expect($t->discount_total)->toBe('150.00')->and($t->discount_authorized_by)->toBeNull();
});

it('blocks discounts for staff without discounts.apply', function () {
    ($this->openDrawer)();
    // The permission comes through the Cashier role, so take it from the role.
    Role::findByName('Cashier')->revokePermissionTo('discounts.apply');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    expect(fn () => ($this->sell)(($this->cart)(['discount' => ['mode' => 'percent', 'value' => '5']]), $this->s->cashierA->fresh()))->toThrow(ValidationException::class, 'cannot give discounts');
});

it('keeps catalog prices unless the user may override them, and wants a reason', function () {
    ($this->openDrawer)();
    $cheap = ['items' => [['type' => 'product', 'id' => $this->screen->id, 'quantity' => 1, 'unit_price' => '200.00']], 'payments' => [['payment_method_id' => ($this->method)('cash')->id, 'amount' => '200.00']]];

    expect(fn () => ($this->sell)(($this->cart)($cheap)))->toThrow(ValidationException::class, 'cannot change the catalog price');

    app(CashDrawerService::class)->open($this->s->managerA, $this->s->a, '0.00');
    expect(fn () => ($this->sell)(($this->cart)($cheap), $this->s->managerA))->toThrow(ValidationException::class, 'reason');
    $t = ($this->sell)(($this->cart)([...$cheap, 'reason' => 'Price matched a competitor']), $this->s->managerA);

    expect($t->grand_total)->toBe('200.00')->and($t->items->sole()->unit_price)->toBe('200.00');
});

it('stops a sale that the shelf cannot cover and leaves everything as it was', function () {
    ($this->openDrawer)();

    expect(fn () => ($this->sell)(($this->cart)(['items' => [
        ['type' => 'product', 'id' => $this->cable->id, 'quantity' => 5],
        ['type' => 'product', 'id' => $this->screen->id, 'quantity' => 11],
    ], 'customer_id' => $this->customer->id, 'payments' => []])))->toThrow(ValidationException::class, 'Not enough stock');

    expect(Transaction::withoutGlobalScopes()->count())->toBe(0)->and(($this->onHand)($this->screen))->toBe(10)->and(($this->onHand)($this->cable))->toBe(20)
        ->and(InventoryMovement::withoutGlobalScopes()->where('movement_type', 'sale')->count())->toBe(0);
});

it('lets a sale go below zero only with the permission and the branch setting', function () {
    app(CashDrawerService::class)->open($this->s->managerA, $this->s->a, '0.00');
    $big = ['items' => [['type' => 'product', 'id' => $this->screen->id, 'quantity' => 12]], 'allow_negative' => true, 'customer_id' => $this->customer->id, 'payments' => []];

    expect(fn () => ($this->sell)($big, $this->s->managerA))->toThrow(ValidationException::class);

    app(SettingsService::class)->updateBranch($this->s->a, ['allow_negative_stock' => true]);
    ($this->sell)($big, $this->s->managerA);

    expect(($this->onHand)($this->screen))->toBe(-2);
});

it('sells a package: one line at the package price, with its products taken from stock', function () {
    ($this->openDrawer)();
    $package = ServicePackage::factory()->create(['organization_id' => $this->org, 'price' => '400.00', 'is_active' => true]);
    ServicePackageItem::query()->create(['package_id' => $package->id, 'service_id' => $this->service->id, 'quantity' => 1]);
    ServicePackageItem::query()->create(['package_id' => $package->id, 'product_id' => $this->screen->id, 'quantity' => 1]);
    ServicePackageItem::query()->create(['package_id' => $package->id, 'product_id' => $this->cable->id, 'quantity' => 2]);

    $t = ($this->sell)(['items' => [['type' => 'package', 'id' => $package->id, 'quantity' => 3]], 'payments' => [['payment_method_id' => ($this->method)('cash')->id, 'amount' => '1200.00']]]);

    expect($t->type)->toBe('package')->and($t->items)->toHaveCount(1)->and($t->grand_total)->toBe('1200.00')
        ->and(($this->onHand)($this->screen))->toBe(7)->and(($this->onHand)($this->cable))->toBe(14)
        // One package costs 100 (screen) + 2 x 10 (cables) = 120.
        ->and($t->items->sole()->unit_cost)->toBe('120.0000')->and($t->total_cost)->toBe('360.00')
        ->and(InventoryMovement::withoutGlobalScopes()->where('movement_type', 'sale')->count())->toBe(2);
});

it('keeps other organizations, other branches and wrong lines out', function () {
    ($this->openDrawer)();
    $foreign = Product::factory()->create(['selling_price' => '10.00']);

    expect(fn () => ($this->sell)(($this->cart)(['items' => [['type' => 'product', 'id' => $foreign->id, 'quantity' => 1]], 'payments' => []])))->toThrow(ValidationException::class, 'not available')
        ->and(fn () => ($this->sell)(($this->cart)(['items' => [], 'payments' => []])))->toThrow(ValidationException::class, 'at least one item')
        ->and(fn () => ($this->sell)(($this->cart)(['items' => [['type' => 'charge', 'description' => '', 'quantity' => 1, 'unit_price' => '5.00']], 'payments' => []])))->toThrow(ValidationException::class, 'Describe')
        ->and(fn () => ($this->sell)(($this->cart)(['customer_id' => Customer::factory()->create()->id])))->toThrow(ModelNotFoundException::class);

    // A cashier of branch B cannot ring up a sale in branch A, and a technician cannot ring up anything.
    $this->actingAs($this->s->cashierB);
    expect(fn () => app(TransactionService::class)->checkout($this->s->cashierB, $this->s->a, ($this->cart)()))->toThrow(HttpException::class);
    $this->actingAs($this->s->technicianA);
    expect(fn () => app(TransactionService::class)->checkout($this->s->technicianA, $this->s->a, ($this->cart)()))->toThrow(HttpException::class);

    expect(Transaction::withoutGlobalScopes()->count())->toBe(0);
});

it('numbers transactions and payments one after another', function () {
    ($this->openDrawer)();
    $a = ($this->sell)(($this->cart)());
    $b = ($this->sell)(($this->cart)());

    expect(substr($b->transaction_number, -5))->toBe(sprintf('%05d', (int) substr($a->transaction_number, -5) + 1))
        ->and($a->transaction_number)->not->toBe($b->transaction_number)
        ->and($a->payments->sole()->payment_number)->not->toBe($b->payments->sole()->payment_number);
});
