<?php

use App\Enums\MovementType;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CashDrawerService;
use App\Services\InventoryService;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->s = scenario();
    $this->org = $this->s->organization->id;
    $this->product = Product::factory()->create(['organization_id' => $this->org, 'selling_price' => '1000.00']);
    $this->customer = Customer::factory()->create(['organization_id' => $this->org]);
    app(InventoryService::class)->move($this->s->managerA, $this->s->a, $this->product, MovementType::PurchaseReceipt, 10, $this->s->a, '400.00');
    $this->method = fn (string $code) => PaymentMethod::withoutGlobalScopes()->where('organization_id', $this->org)->where('code', $code)->firstOrFail();
    $this->drawer = app(CashDrawerService::class)->open($this->s->cashierA, $this->s->a, '500.00');

    // A 1,000.00 sale on account with 300.00 paid in cash. 700.00 is still owed.
    $this->actingAs($this->s->cashierA)->post(route('pos.checkout'), [
        'branch_id' => $this->s->a->id, 'customer_id' => $this->customer->id,
        'items' => [['type' => 'product', 'id' => $this->product->id, 'quantity' => 1]],
        'payments' => [['payment_method_id' => ($this->method)('cash')->id, 'amount' => '300.00']],
    ])->assertSessionHasNoErrors();
    $this->transaction = Transaction::withoutGlobalScopes()->sole();
    $this->pay = fn (array $o = [], $user = null) => $this->actingAs($user ?? $this->s->cashierA)->post(route('transactions.payments.store', $this->transaction), [
        'payment_method_id' => ($this->method)('cash')->id, 'amount' => '200.00', ...$o,
    ]);
});

it('takes a later payment and brings the balance down', function () {
    ($this->pay)(['tendered' => '250.00'])->assertSessionHasNoErrors();

    $t = $this->transaction->fresh();
    $payment = Payment::withoutGlobalScopes()->latest('id')->firstOrFail();
    expect($t->amount_paid)->toBe('500.00')->and($t->balance)->toBe('500.00')
        ->and($payment->amount)->toBe('200.00')->and($payment->change_given)->toBe('50.00')->and($payment->kind)->toBe('payment')
        ->and($payment->cash_drawer_id)->toBe($this->drawer->id)
        ->and((string) app(CashDrawerService::class)->expected($this->drawer))->toBe('1000.00');

    // The rest, by e-wallet this time.
    ($this->pay)(['payment_method_id' => ($this->method)('gcash')->id, 'amount' => '500.00', 'reference_no' => 'GC-55'])->assertSessionHasNoErrors();
    expect($t->fresh()->balance)->toBe('0.00')->and($t->fresh()->amount_paid)->toBe('1000.00');
});

it('refuses a payment above the balance, without a reference, or after the transaction is paid', function () {
    ($this->pay)(['amount' => '700.01'])->assertSessionHasErrors('amount');
    ($this->pay)(['payment_method_id' => ($this->method)('gcash')->id, 'amount' => '100.00'])->assertSessionHasErrors('amount');
    ($this->pay)(['amount' => '0'])->assertSessionHasErrors('amount');
    ($this->pay)(['amount' => '700.00', 'tendered' => '600.00'])->assertSessionHasErrors('amount');
    expect($this->transaction->fresh()->amount_paid)->toBe('300.00');

    ($this->pay)(['amount' => '700.00'])->assertSessionHasNoErrors();
    ($this->pay)(['amount' => '1.00'])->assertSessionHasErrors('amount');
    expect(Payment::withoutGlobalScopes()->count())->toBe(2);
});

it('refuses cash when the cashier has no open drawer', function () {
    app(CashDrawerService::class)->close($this->s->cashierA, $this->drawer, '800.00', 'Done');

    ($this->pay)()->assertSessionHasErrors('amount');
    ($this->pay)(['payment_method_id' => ($this->method)('maya')->id, 'reference_no' => 'MY-1'])->assertSessionHasNoErrors();
    expect($this->transaction->fresh()->amount_paid)->toBe('500.00');
});

it('lets only people who may see the transaction pay it', function () {
    ($this->pay)([], $this->s->cashierB)->assertNotFound();
    ($this->pay)([], $this->s->managerB)->assertNotFound();
    ($this->pay)([], $this->s->technicianA)->assertForbidden();

    // Another cashier in the same branch did not ring it up, so it is not theirs to see.
    $other = User::factory()->create(['organization_id' => $this->org]);
    $other->assignRole('Cashier');
    $other->branches()->attach($this->s->a->id);
    ($this->pay)([], $other)->assertNotFound();

    // A manager of the branch can take the payment, with their own drawer.
    app(CashDrawerService::class)->open($this->s->managerA, $this->s->a, '0.00');
    ($this->pay)([], $this->s->managerA)->assertSessionHasNoErrors();
    expect($this->transaction->fresh()->amount_paid)->toBe('500.00');
});

it('shows the payment form only while something is owed', function () {
    $this->actingAs($this->s->cashierA)->get(route('transactions.show', $this->transaction))->assertInertia(fn (Assert $page) => $page
        ->where('can.pay', true)->where('drawerOpen', true)->has('methods', 4)->where('transaction.balance', '700.00'));

    ($this->pay)(['amount' => '700.00']);
    $this->get(route('transactions.show', $this->transaction))->assertInertia(fn (Assert $page) => $page->where('can.pay', false)->where('transaction.balance', '0.00'));
});
