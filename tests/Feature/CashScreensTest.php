<?php

use App\Enums\MovementType;
use App\Models\CashDrawer;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\RepairJob;
use App\Models\Transaction;
use App\Services\CashDrawerService;
use App\Services\InventoryService;
use App\Services\RepairBilling;
use App\Services\SettingsService;
use App\Support\NotificationItem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    Storage::fake('local');
    $this->s = scenario();
    $this->org = $this->s->organization->id;
    $this->drawers = app(CashDrawerService::class);
    $this->method = fn (string $code) => PaymentMethod::withoutGlobalScopes()->where('organization_id', $this->org)->where('code', $code)->firstOrFail();
    $this->category = ExpenseCategory::withoutGlobalScopes()->where('organization_id', $this->org)->where('name', 'Supplies')->firstOrFail();
    $this->customer = Customer::factory()->create(['organization_id' => $this->org, 'full_name' => 'Maria Santos']);
});

// Drawers ----------------------------------------------------------------

it('lists a cashier their own drawers and a manager every drawer in the branch', function () {
    $mine = $this->drawers->open($this->s->cashierA, $this->s->a, '100.00');
    $theirs = $this->drawers->open($this->s->managerA, $this->s->a, '50.00');
    $this->drawers->open($this->s->cashierB, $this->s->b, '10.00');

    $this->actingAs($this->s->cashierA)->get(route('cash-drawers.index'))->assertInertia(fn (Assert $page) => $page
        ->component('cash/drawers/Index')->where('drawers.total', 1)->where('drawers.data.0.id', $mine->id)->where('seesAll', false));
    $this->get(route('cash-drawers.show', $theirs))->assertNotFound();

    $this->actingAs($this->s->managerA)->get(route('cash-drawers.index'))->assertInertia(fn (Assert $page) => $page->where('drawers.total', 2)->where('seesAll', true));
    $this->get(route('cash-drawers.show', $mine))->assertOk();
    $this->actingAs($this->s->managerB)->get(route('cash-drawers.show', $mine))->assertNotFound();
    $this->actingAs($this->s->technicianA)->get(route('cash-drawers.index'))->assertForbidden();
});

it('shows a drawer with its movements, what is expected and what came in by other means', function () {
    $drawer = $this->drawers->open($this->s->cashierA, $this->s->a, '100.00');
    $product = Product::factory()->create(['organization_id' => $this->org, 'selling_price' => '300.00']);
    app(InventoryService::class)->move($this->s->managerA, $this->s->a, $product, MovementType::PurchaseReceipt, 5, $this->s->a, '100.00');
    $this->actingAs($this->s->cashierA)->post(route('pos.checkout'), [
        'branch_id' => $this->s->a->id, 'items' => [['type' => 'product', 'id' => $product->id, 'quantity' => 1]],
        'payments' => [['payment_method_id' => ($this->method)('cash')->id, 'amount' => '200.00'], ['payment_method_id' => ($this->method)('gcash')->id, 'amount' => '100.00', 'reference_no' => 'GC-1']],
        'customer_id' => $this->customer->id,
    ])->assertSessionHasNoErrors();
    $this->post(route('cash-drawers.movements.store', $drawer), ['direction' => 'out', 'amount' => '30.00', 'reason' => 'Bank drop'])->assertSessionHasNoErrors();

    $this->get(route('cash-drawers.show', $drawer))->assertInertia(fn (Assert $page) => $page
        ->component('cash/drawers/Show')->where('drawer.expected_cash', '270.00')->where('drawer.status', 'open')->has('movements', 3)
        ->where('movements.1.type', 'sale')->where('movements.1.amount', '200.00')->where('movements.2.type', 'cash_out')
        ->has('nonCash', 1)->where('nonCash.0.method', 'GCash')->where('nonCash.0.total', '100.00')
        ->where('can.move', true)->where('can.close', true)->where('can.reconcile', false)->where('can.seeVariance', true));
});

it('lets a cashier close their drawer and see the variance, and a manager reconcile it', function () {
    $drawer = $this->drawers->open($this->s->cashierA, $this->s->a, '100.00');

    $this->actingAs($this->s->cashierA)->post(route('cash-drawers.close', $drawer), ['counted_cash' => '70.00'])->assertSessionHasErrors('close_note');
    $this->post(route('cash-drawers.close', $drawer), ['counted_cash' => '70.00', 'close_note' => 'Paid a courier'])->assertSessionHasNoErrors();

    $this->get(route('cash-drawers.show', $drawer))->assertInertia(fn (Assert $page) => $page
        ->where('drawer.status', 'closed')->where('drawer.expected_cash', '100.00')->where('drawer.counted_cash', '70.00')->where('drawer.variance', '-30.00')
        ->where('can.reconcile', false)->where('can.close', false));
    $this->post(route('cash-drawers.reconcile', $drawer))->assertForbidden();

    $this->actingAs($this->s->managerA)->post(route('cash-drawers.reconcile', $drawer), [])->assertSessionHasErrors('reconcile_note');
    $this->post(route('cash-drawers.reconcile', $drawer), ['reconcile_note' => 'Courier receipt seen'])->assertSessionHasNoErrors();
    expect($drawer->fresh()->status)->toBe('reconciled');
});

it('hides expected cash and variance from someone who may not see them', function () {
    $drawer = $this->drawers->open($this->s->cashierA, $this->s->a, '100.00');
    $this->drawers->close($this->s->cashierA, $drawer, '90.00', 'Short');
    Role::findByName('Cashier')->revokePermissionTo('cash-drawer.view-variance');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $this->actingAs($this->s->cashierA->fresh())->get(route('cash-drawers.show', $drawer))->assertInertia(fn (Assert $page) => $page
        ->where('drawer.expected_cash', null)->where('drawer.variance', null)->where('drawer.counted_cash', '90.00')->where('can.seeVariance', false));
    $this->get(route('cash-drawers.index'))->assertInertia(fn (Assert $page) => $page->where('drawers.data.0.variance', null));
});

it('records cash in and out through the form and refuses what the drawer cannot cover', function () {
    $drawer = $this->drawers->open($this->s->cashierA, $this->s->a, '100.00');
    $this->actingAs($this->s->cashierA);

    $this->post(route('cash-drawers.movements.store', $drawer), ['direction' => 'in', 'amount' => '25.50', 'reason' => 'Change money'])->assertSessionHasNoErrors();
    $this->post(route('cash-drawers.movements.store', $drawer), ['direction' => 'out', 'amount' => '500.00', 'reason' => 'Too much'])->assertSessionHasErrors('amount');
    $this->post(route('cash-drawers.movements.store', $drawer), ['direction' => 'out', 'amount' => '5.00', 'reason' => ''])->assertSessionHasErrors('reason');
    $this->post(route('cash-drawers.movements.store', $drawer), ['direction' => 'sideways', 'amount' => '5.00', 'reason' => 'x'])->assertSessionHasErrors('direction');
    expect((string) $this->drawers->expected($drawer))->toBe('125.50');

    $this->actingAs($this->s->managerA)->post(route('cash-drawers.movements.store', $drawer), ['direction' => 'in', 'amount' => '5.00', 'reason' => 'Not mine'])->assertForbidden();
});

// Unreconciled drawers ---------------------------------------------------

it('tells managers once about a closed drawer that waited too long', function () {
    $old = $this->drawers->open($this->s->cashierA, $this->s->a, '100.00');
    $this->drawers->close($this->s->cashierA, $old, '100.00', null);
    CashDrawer::withoutGlobalScopes()->whereKey($old->id)->update(['closed_at' => now()->subHours(25)]);
    $fresh = $this->drawers->open($this->s->cashierA, $this->s->a, '50.00');
    $this->drawers->close($this->s->cashierA, $fresh, '50.00', null);
    $other = $this->drawers->open($this->s->cashierB, $this->s->b, '50.00');
    $this->drawers->close($this->s->cashierB, $other, '50.00', null);
    CashDrawer::withoutGlobalScopes()->whereKey($other->id)->update(['closed_at' => now()->subHours(30)]);
    $alerts = fn ($user) => $user->fresh()->notifications()->where('data->kind', 'cash.unreconciled')->get();

    $this->artisan('cash:unreconciled')->assertSuccessful();
    $this->artisan('cash:unreconciled')->assertSuccessful();

    expect($alerts($this->s->managerA))->toHaveCount(1)->and($alerts($this->s->owner))->toHaveCount(2)
        ->and($alerts($this->s->cashierA))->toHaveCount(0)->and($alerts($this->s->managerB))->toHaveCount(1)
        ->and(NotificationItem::make($alerts($this->s->managerA)->sole())['url'])->toBe('/cash-drawers/'.$old->id);

    // Reconciled drawers are left alone, and so are ones nobody has closed.
    $open = $this->drawers->open($this->s->managerA, $this->s->a, '0.00');
    CashDrawer::withoutGlobalScopes()->whereKey($open->id)->update(['opened_at' => now()->subDays(3)]);
    $this->artisan('cash:unreconciled')->assertSuccessful();
    expect($alerts($this->s->managerA))->toHaveCount(1);
});

it('waits as long as the setting says before reminding', function () {
    app(SettingsService::class)->update($this->s->organization, 'sales', ['drawer_unreconciled_hours' => 72]);
    $drawer = $this->drawers->open($this->s->cashierA, $this->s->a, '100.00');
    $this->drawers->close($this->s->cashierA, $drawer, '100.00', null);
    CashDrawer::withoutGlobalScopes()->whereKey($drawer->id)->update(['closed_at' => now()->subHours(48)]);

    $this->artisan('cash:unreconciled')->assertSuccessful();
    expect($this->s->managerA->fresh()->notifications()->where('data->kind', 'cash.unreconciled')->count())->toBe(0);

    CashDrawer::withoutGlobalScopes()->whereKey($drawer->id)->update(['closed_at' => now()->subHours(73)]);
    $this->artisan('cash:unreconciled')->assertSuccessful();
    expect($this->s->managerA->fresh()->notifications()->where('data->kind', 'cash.unreconciled')->count())->toBe(1);
});

it('is scheduled every hour', function () {
    $this->artisan('schedule:list')->expectsOutputToContain('cash:unreconciled')->assertSuccessful();
});

// Expenses ---------------------------------------------------------------

it('records a cash expense from the drawer, with a receipt photo', function () {
    $drawer = $this->drawers->open($this->s->cashierA, $this->s->a, '300.00');

    $this->actingAs($this->s->cashierA)->post(route('expenses.store'), [
        'branch_id' => $this->s->a->id, 'expense_category_id' => $this->category->id, 'amount' => '120.00', 'expense_date' => today()->toDateString(),
        'payee' => 'Ace Hardware', 'description' => 'Screwdriver set', 'payment_method_id' => ($this->method)('cash')->id,
        'receipt' => UploadedFile::fake()->image('receipt.jpg', 400, 600),
    ])->assertSessionHasNoErrors();

    $e = Expense::withoutGlobalScopes()->sole();
    expect($e->expense_number)->toContain('EX')->and($e->status)->toBe('posted')->and($e->cash_drawer_id)->toBe($drawer->id)->and($e->created_by)->toBe($this->s->cashierA->id)
        ->and($e->approved_by)->toBeNull()->and($e->receipt_path)->not->toBeNull()
        ->and((string) $this->drawers->expected($drawer))->toBe('180.00');
    Storage::disk('local')->assertExists($e->receipt_path);
    $this->assertDatabaseHas('cash_movements', ['expense_id' => $e->id, 'type' => 'expense', 'direction' => 'out', 'amount' => '120.00']);
    $this->assertDatabaseHas('audit_logs', ['event' => 'expense.recorded', 'auditable_id' => $e->id]);
    $this->get(route('expenses.receipt', $e))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
});

it('needs an open drawer with enough cash for a cash expense, but not for e-wallet', function () {
    $payload = fn (array $o = []) => ['branch_id' => $this->s->a->id, 'expense_category_id' => $this->category->id, 'amount' => '120.00', 'expense_date' => today()->toDateString(), 'payee' => 'Ace', 'payment_method_id' => ($this->method)('cash')->id, ...$o];
    $this->actingAs($this->s->cashierA);

    $this->post(route('expenses.store'), $payload())->assertSessionHasErrors('payment_method_id');
    $this->drawers->open($this->s->cashierA, $this->s->a, '100.00');
    $this->post(route('expenses.store'), $payload())->assertSessionHasErrors('amount');
    expect(Expense::withoutGlobalScopes()->count())->toBe(0);

    $this->post(route('expenses.store'), $payload(['payment_method_id' => ($this->method)('gcash')->id]))->assertSessionHasNoErrors();
    $e = Expense::withoutGlobalScopes()->sole();
    expect($e->cash_drawer_id)->toBeNull()->and(DB::table('cash_movements')->where('type', 'expense')->count())->toBe(0);
});

it('limits what a cashier may spend and lets a manager spend more', function () {
    $payload = fn (array $o = []) => ['branch_id' => $this->s->a->id, 'expense_category_id' => $this->category->id, 'amount' => '500.01', 'expense_date' => today()->toDateString(), 'payee' => 'Landlord', 'payment_method_id' => ($this->method)('bank_transfer')->id, ...$o];

    $this->actingAs($this->s->cashierA)->post(route('expenses.store'), $payload())->assertSessionHasErrors('amount');
    $this->post(route('expenses.store'), $payload(['amount' => '500.00']))->assertSessionHasNoErrors();
    $this->actingAs($this->s->managerA)->post(route('expenses.store'), $payload(['amount' => '5000.00']))->assertSessionHasNoErrors();

    expect(Expense::withoutGlobalScopes()->count())->toBe(2)->and(Expense::withoutGlobalScopes()->latest('id')->first()->approved_by)->toBe($this->s->managerA->id);
    app(SettingsService::class)->update($this->s->organization, 'sales', ['cashier_expense_limit' => '1000.00']);
    $this->actingAs($this->s->cashierA)->post(route('expenses.store'), $payload(['amount' => '999.00']))->assertSessionHasNoErrors();
});

it('validates an expense and keeps other organizations out of it', function (array $override, string $field) {
    $this->actingAs($this->s->managerA)->post(route('expenses.store'), [
        'branch_id' => $this->s->a->id, 'expense_category_id' => $this->category->id, 'amount' => '10.00', 'expense_date' => today()->toDateString(),
        'payee' => 'Ace', 'payment_method_id' => ($this->method)('gcash')->id, ...$override,
    ])->assertSessionHasErrors($field);

    expect(Expense::withoutGlobalScopes()->count())->toBe(0);
})->with([
    'no payee' => [['payee' => ''], 'payee'],
    'zero amount' => [['amount' => '0'], 'amount'],
    'future date' => [['expense_date' => '2999-01-01'], 'expense_date'],
    'foreign category' => [['expense_category_id' => 999999], 'expense_category_id'],
    'foreign branch' => [['branch_id' => 999999], 'branch_id'],
    'not an image' => [['receipt' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')], 'receipt'],
]);

it('shows managers every expense and everyone else only their own, and keeps receipts private', function () {
    $this->actingAs($this->s->managerA);
    $base = ['branch_id' => $this->s->a->id, 'expense_category_id' => $this->category->id, 'amount' => '10.00', 'expense_date' => today()->toDateString(), 'payee' => 'Ace', 'payment_method_id' => ($this->method)('gcash')->id];
    $this->post(route('expenses.store'), [...$base, 'receipt' => UploadedFile::fake()->image('a.jpg')]);
    $this->actingAs($this->s->cashierA)->post(route('expenses.store'), $base);
    $manager = Expense::withoutGlobalScopes()->where('created_by', $this->s->managerA->id)->firstOrFail();

    $this->get(route('expenses.index'))->assertInertia(fn (Assert $page) => $page->where('expenses.total', 1)->where('can.approve', false));
    $this->get(route('expenses.receipt', $manager))->assertNotFound();
    $this->actingAs($this->s->managerA)->get(route('expenses.index'))->assertInertia(fn (Assert $page) => $page->where('expenses.total', 2)->where('can.approve', true));
    $this->get(route('expenses.receipt', $manager))->assertOk();
    $this->actingAs($this->s->managerB)->get(route('expenses.receipt', $manager))->assertNotFound();
    $this->actingAs($this->s->technicianA)->get(route('expenses.index'))->assertForbidden();
});

it('voids an expense with a reason, returning cash to the drawer it came from', function () {
    $drawer = $this->drawers->open($this->s->cashierA, $this->s->a, '300.00');
    $this->actingAs($this->s->cashierA)->post(route('expenses.store'), ['branch_id' => $this->s->a->id, 'expense_category_id' => $this->category->id, 'amount' => '120.00', 'expense_date' => today()->toDateString(), 'payee' => 'Ace', 'payment_method_id' => ($this->method)('cash')->id]);
    $e = Expense::withoutGlobalScopes()->sole();

    $this->post(route('expenses.void', $e), ['reason' => 'x'])->assertForbidden();
    $this->actingAs($this->s->managerA)->post(route('expenses.void', $e), ['reason' => ''])->assertSessionHasErrors('reason');
    $this->post(route('expenses.void', $e), ['reason' => 'Entered twice'])->assertSessionHasNoErrors();

    expect($e->fresh()->status)->toBe('voided')->and($e->fresh()->void_reason)->toBe('Entered twice')->and((string) $this->drawers->expected($drawer))->toBe('300.00')
        ->and(DB::table('cash_movements')->where('expense_id', $e->id)->count())->toBe(2);
    $this->post(route('expenses.void', $e), ['reason' => 'again'])->assertSessionHasErrors('reason');
});

it('will not void a cash expense whose drawer has been counted', function () {
    $drawer = $this->drawers->open($this->s->cashierA, $this->s->a, '300.00');
    $this->actingAs($this->s->cashierA)->post(route('expenses.store'), ['branch_id' => $this->s->a->id, 'expense_category_id' => $this->category->id, 'amount' => '120.00', 'expense_date' => today()->toDateString(), 'payee' => 'Ace', 'payment_method_id' => ($this->method)('cash')->id]);
    $this->drawers->close($this->s->cashierA, $drawer, '180.00', null);
    $e = Expense::withoutGlobalScopes()->sole();

    $this->actingAs($this->s->managerA)->post(route('expenses.void', $e), ['reason' => 'Late'])->assertSessionHasErrors('reason');
    expect($e->fresh()->status)->toBe('posted');
});

// Outstanding balances ---------------------------------------------------

it('lists what customers owe, oldest first, with a total', function () {
    $product = Product::factory()->create(['organization_id' => $this->org, 'selling_price' => '1000.00']);
    app(InventoryService::class)->move($this->s->managerA, $this->s->a, $product, MovementType::PurchaseReceipt, 20, $this->s->a, '100.00');
    $this->drawers->open($this->s->cashierA, $this->s->a, '0.00');
    $sell = fn (string $paid, ?int $customer = null) => $this->actingAs($this->s->cashierA)->post(route('pos.checkout'), [
        'branch_id' => $this->s->a->id, 'customer_id' => $customer ?? $this->customer->id, 'items' => [['type' => 'product', 'id' => $product->id, 'quantity' => 1]],
        'payments' => $paid === '0' ? [] : [['payment_method_id' => ($this->method)('cash')->id, 'amount' => $paid]],
    ])->assertSessionHasNoErrors();
    $sell('300.00');
    $sell('0');
    $sell('1000.00');
    $first = Transaction::withoutGlobalScopes()->orderBy('id')->first();
    $first->forceFill(['transacted_at' => now()->subDays(40)])->save();

    $job = RepairJob::factory()->create(['branch_id' => $this->s->a->id, 'received_by' => $this->s->cashierA->id, 'status_code' => 'in_progress', 'estimated_cost' => '600.00']);
    app(RepairBilling::class)->sync($job);

    $this->get(route('balances.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('transactions/Balances')->where('summary.count', 3)->where('summary.total', '2300.00')->where('balances.data.0.id', $first->id)
        ->where('balances.data.0.balance', '700.00')->where('balances.data.0.days', 40)->where('canPay', true));

    $count = fn (array $q) => $this->get(route('balances.index', $q))->viewData('page')['props']['balances']['total'];
    expect($count(['search' => 'Maria']))->toBe(2)->and($count(['older_than' => 30]))->toBe(1)->and($count(['search' => $first->transaction_number]))->toBe(1);
});

it('keeps balances to what the user may see, and leaves out voided and paid ones', function () {
    $product = Product::factory()->create(['organization_id' => $this->org, 'selling_price' => '100.00']);
    app(InventoryService::class)->move($this->s->managerA, $this->s->a, $product, MovementType::PurchaseReceipt, 5, $this->s->a, '10.00');
    foreach ([$this->s->cashierA, $this->s->managerA] as $user) {
        $this->actingAs($user)->post(route('pos.checkout'), ['branch_id' => $this->s->a->id, 'customer_id' => $this->customer->id, 'items' => [['type' => 'product', 'id' => $product->id, 'quantity' => 1]], 'payments' => []]);
    }
    Transaction::withoutGlobalScopes()->orderBy('id')->first()->forceFill(['status' => 'voided'])->save();

    $this->actingAs($this->s->cashierA)->get(route('balances.index'))->assertInertia(fn (Assert $page) => $page->where('summary.count', 0));
    $this->actingAs($this->s->managerA)->get(route('balances.index'))->assertInertia(fn (Assert $page) => $page->where('summary.count', 1));
    $this->actingAs($this->s->managerB)->get(route('balances.index'))->assertInertia(fn (Assert $page) => $page->where('summary.count', 0));
    $this->actingAs($this->s->technicianA)->get(route('balances.index'))->assertForbidden();
});
