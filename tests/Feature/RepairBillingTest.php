<?php

use App\Enums\MovementType;
use App\Models\CashMovement;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\RepairJob;
use App\Models\RepairLabor;
use App\Models\RepairPart;
use App\Models\Transaction;
use App\Services\CashDrawerService;
use App\Services\InventoryService;
use App\Services\SettingsService;
use App\Services\WarrantyService;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    Storage::fake('local');
    $this->s = scenario();
    $this->org = $this->s->organization->id;
    $this->method = fn (string $code) => PaymentMethod::withoutGlobalScopes()->where('organization_id', $this->org)->where('code', $code)->firstOrFail();
    $this->intake = fn (array $o = [], $user = null) => $this->actingAs($user ?? $this->s->cashierA)->post(route('repairs.store'), [
        'branch_id' => $this->s->a->id, 'customer_mode' => 'new', 'new_customer_name' => 'Maria Santos', 'new_customer_phone' => '0917-123-4567',
        'device_mode' => 'new', 'brand_text' => 'Samsung', 'model_text' => 'Galaxy A12', 'reported_problem' => 'Cracked screen', 'estimated_cost' => '1500.00', ...$o,
    ]);
    $this->job = fn (array $o = []) => RepairJob::factory()->create([
        'branch_id' => $this->s->a->id, 'received_by' => $this->s->cashierA->id, 'technician_id' => $this->s->technicianA->id,
        'status_code' => 'in_progress', 'estimated_cost' => '1000.00', 'balance' => '1000.00', ...$o,
    ]);
    $this->pay = fn ($user, RepairJob $job, array $o = []) => $this->actingAs($user)->post(route('repairs.payments.store', $job), [
        'payment_method_id' => ($this->method)('gcash')->id, 'amount' => '400.00', 'reference_no' => 'GC-1', ...$o,
    ]);
    $this->txn = fn (RepairJob $job) => Transaction::withoutGlobalScopes()->where('repair_job_id', $job->id)->firstOrFail();
});

it('opens the bill when the device is received, billed at the estimate', function () {
    ($this->intake)()->assertSessionHasNoErrors();

    $job = RepairJob::firstOrFail();
    $t = ($this->txn)($job);
    expect($job->transaction_id)->toBe($t->id)->and($t->type)->toBe('repair')->and($t->status)->toBe('open')->and($t->customer_id)->toBe($job->customer_id)
        ->and($t->cashier_id)->toBe($this->s->cashierA->id)->and($t->grand_total)->toBe('1500.00')->and($t->balance)->toBe('1500.00')
        ->and($t->transaction_number)->toContain('TX')->and($t->customer_snapshot['full_name'])->toBe('Maria Santos')
        ->and($t->items)->toHaveCount(1)->and($t->items->sole()->description)->toBe('Repair (estimate)')
        ->and($job->down_payment)->toBe('0.00')->and($job->balance)->toBe('1500.00');
});

it('takes a down payment at intake by e-wallet, in one step', function () {
    ($this->intake)(['down_payment' => '500.00', 'payment_method_id' => ($this->method)('gcash')->id, 'reference_no' => 'GC-9'])->assertSessionHasNoErrors();

    $job = RepairJob::firstOrFail();
    $payment = Payment::withoutGlobalScopes()->sole();
    expect($payment->kind)->toBe('down_payment')->and($payment->amount)->toBe('500.00')->and($payment->reference_no)->toBe('GC-9')->and($payment->received_by)->toBe($this->s->cashierA->id)
        ->and($job->down_payment)->toBe('500.00')->and($job->balance)->toBe('1000.00')->and(($this->txn)($job)->amount_paid)->toBe('500.00');
});

it('takes a cash down payment through the cashier drawer, or refuses and keeps no job', function () {
    $cash = ['down_payment' => '300.00', 'payment_method_id' => ($this->method)('cash')->id, 'tendered' => '500.00'];

    ($this->intake)($cash)->assertSessionHasErrors('amount');
    expect(RepairJob::count())->toBe(0)->and(Transaction::withoutGlobalScopes()->count())->toBe(0)->and(Payment::withoutGlobalScopes()->count())->toBe(0);

    $drawer = app(CashDrawerService::class)->open($this->s->cashierA, $this->s->a, '100.00');
    ($this->intake)($cash)->assertSessionHasNoErrors();

    $payment = Payment::withoutGlobalScopes()->sole();
    expect($payment->change_given)->toBe('200.00')->and((string) app(CashDrawerService::class)->expected($drawer))->toBe('400.00')
        ->and(CashMovement::withoutGlobalScopes()->where('payment_id', $payment->id)->sole()->amount)->toBe('300.00');
});

it('validates the intake down payment', function (array $override, string $field) {
    ($this->intake)($override)->assertSessionHasErrors($field);

    expect(RepairJob::count())->toBe(0);
})->with([
    'no method' => [['down_payment' => '100.00'], 'payment_method_id'],
    'negative' => [['down_payment' => '-5', 'payment_method_id' => 1], 'down_payment'],
    'reference missing for gcash' => [['down_payment' => '100.00', 'payment_method_id' => 'gcash'], 'payment_method_id'],
]);

it('refuses an intake down payment above the estimate or from someone who cannot take payments', function () {
    ($this->intake)(['down_payment' => '1500.01', 'payment_method_id' => ($this->method)('gcash')->id, 'reference_no' => 'X'])->assertSessionHasErrors('amount');
    expect(RepairJob::count())->toBe(0);

    $this->s->cashierA->forgetCachedPermissions();
    Role::findByName('Cashier')->revokePermissionTo('payments.accept');
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    ($this->intake)(['down_payment' => '100.00', 'payment_method_id' => ($this->method)('gcash')->id, 'reference_no' => 'X'], $this->s->cashierA->fresh())->assertSessionHasErrors('down_payment');
});

it('rebuilds the bill from labor and parts, and links each line', function () {
    $job = ($this->job)();
    $screen = Product::factory()->create(['organization_id' => $this->org, 'name' => 'Galaxy screen', 'sku' => 'SCR-1', 'selling_price' => '250.00']);
    app(InventoryService::class)->move($this->s->managerA, $this->s->a, $screen, MovementType::PurchaseReceipt, 5, $this->s->a, '100.00');

    $this->actingAs($this->s->managerA)->post(route('repairs.charges.store', $job), ['kind' => 'additional', 'description' => 'Labor', 'amount' => '300.00'])->assertSessionHasNoErrors();
    $this->post(route('repairs.parts.store', $job), ['product_id' => $screen->id, 'quantity' => 2])->assertSessionHasNoErrors();

    $t = ($this->txn)($job);
    $labor = RepairLabor::firstOrFail();
    $part = RepairPart::firstOrFail();
    expect($t->grand_total)->toBe('800.00')->and($t->subtotal)->toBe('800.00')->and($t->total_cost)->toBe('200.00')->and($t->items)->toHaveCount(2)
        ->and($t->items->pluck('description')->all())->toBe(['Labor', 'Galaxy screen'])
        ->and($labor->transaction_item_id)->not->toBeNull()->and($part->transaction_item_id)->not->toBeNull()
        ->and($t->items->firstWhere('id', $part->transaction_item_id)->quantity)->toBe(2)
        ->and($job->fresh()->balance)->toBe('800.00');

    // Returning the part takes it off the bill.
    $this->post(route('repairs.parts.return', [$job, $part]), ['reason' => 'Unused'])->assertSessionHasNoErrors();
    expect(($this->txn)($job)->grand_total)->toBe('300.00')->and(($this->txn)($job)->items)->toHaveCount(1)->and($job->fresh()->balance)->toBe('300.00');
});

it('works out tax on the bill from the sales settings', function () {
    app(SettingsService::class)->update($this->s->organization, 'sales', ['tax_rate' => '12.00', 'prices_tax_inclusive' => false]);
    $job = ($this->job)();

    $this->actingAs($this->s->managerA)->post(route('repairs.charges.store', $job), ['kind' => 'additional', 'description' => 'Labor', 'amount' => '500.00']);

    $t = ($this->txn)($job);
    expect($t->subtotal)->toBe('500.00')->and($t->tax_total)->toBe('60.00')->and($t->grand_total)->toBe('560.00')->and($job->fresh()->balance)->toBe('560.00');
});

it('takes a down payment, then the balance, and keeps the job amounts in step', function () {
    $job = ($this->job)();

    ($this->pay)($this->s->cashierA, $job)->assertSessionHasNoErrors();
    expect($job->fresh()->down_payment)->toBe('400.00')->and($job->fresh()->balance)->toBe('600.00')
        ->and(Payment::withoutGlobalScopes()->sole()->kind)->toBe('down_payment');

    $job->forceFill(['status_code' => 'ready_for_pickup'])->saveQuietly();
    ($this->pay)($this->s->cashierA, $job, ['amount' => '600.00', 'reference_no' => 'GC-2'])->assertSessionHasNoErrors();
    expect($job->fresh()->down_payment)->toBe('1000.00')->and($job->fresh()->balance)->toBe('0.00')
        ->and(Payment::withoutGlobalScopes()->latest('id')->first()->kind)->toBe('balance');

    ($this->pay)($this->s->cashierA, $job, ['amount' => '1.00'])->assertSessionHasErrors('amount');
});

it('refuses payments that are too big, lack a reference, or come from the wrong people', function () {
    $job = ($this->job)();

    ($this->pay)($this->s->cashierA, $job, ['amount' => '1000.01'])->assertSessionHasErrors('amount');
    ($this->pay)($this->s->cashierA, $job, ['reference_no' => null])->assertSessionHasErrors('amount');
    ($this->pay)($this->s->cashierA, $job, ['payment_method_id' => ($this->method)('cash')->id, 'reference_no' => null])->assertSessionHasErrors('amount');
    ($this->pay)($this->s->technicianA, $job)->assertForbidden();
    ($this->pay)($this->s->inventoryA, $job)->assertForbidden();
    ($this->pay)($this->s->cashierB, $job)->assertNotFound();
    ($this->pay)($this->s->managerB, $job)->assertNotFound();

    expect(Payment::withoutGlobalScopes()->count())->toBe(0);
});

it('lets a job that was billed before payments existed get its bill on first use', function () {
    $job = ($this->job)();
    expect($job->transaction_id)->toBeNull();

    ($this->pay)($this->s->managerA, $job)->assertSessionHasNoErrors();

    expect($job->fresh()->transaction_id)->not->toBeNull()->and(($this->txn)($job)->grand_total)->toBe('1000.00');
});

it('blocks release until the bill is paid, then completes the bill as a sale', function () {
    $job = ($this->job)(['status_code' => 'ready_for_pickup']);
    $release = fn ($user = null) => $this->actingAs($user ?? $this->s->cashierA)->patch(route('repairs.status', $job), ['status' => 'released', 'from' => 'ready_for_pickup', 'confirm_name' => $job->customer->full_name]);

    $release()->assertSessionHasErrors('status');
    ($this->pay)($this->s->cashierA, $job, ['amount' => '1000.00'])->assertSessionHasNoErrors();
    $release()->assertSessionHasNoErrors();

    $t = ($this->txn)($job);
    expect($job->fresh()->status_code)->toBe('released')->and($t->status)->toBe('completed')->and($t->balance)->toBe('0.00')
        ->and($t->transacted_at->toDateTimeString())->toBe($job->fresh()->released_at->toDateTimeString());
    // A finished bill is not rewritten.
    $this->actingAs($this->s->managerA)->post(route('repairs.charges.store', $job), ['kind' => 'additional', 'description' => 'Late', 'amount' => '50.00'])->assertForbidden();
    expect(($this->txn)($job)->grand_total)->toBe('1000.00');
});

it('lets a manager release with a waived balance, which stays owed on the bill', function () {
    $job = ($this->job)(['status_code' => 'ready_for_pickup']);

    $this->actingAs($this->s->managerA)->patch(route('repairs.status', $job), [
        'status' => 'released', 'from' => 'ready_for_pickup', 'confirm_name' => $job->customer->full_name, 'override_balance' => true, 'remarks' => 'Customer will pay on Friday',
    ])->assertSessionHasNoErrors();

    $t = ($this->txn)($job);
    expect($t->status)->toBe('completed')->and($t->balance)->toBe('1000.00')->and($job->fresh()->balance)->toBe('1000.00');

    // The balance can still be collected later, from the bill.
    app(CashDrawerService::class)->open($this->s->managerA, $this->s->a, '0.00');
    $this->post(route('transactions.payments.store', $t), ['payment_method_id' => ($this->method)('cash')->id, 'amount' => '1000.00'])->assertSessionHasNoErrors();
    expect($t->fresh()->balance)->toBe('0.00');
});

it('voids the bill of a cancelled job, but not while money is held on it', function () {
    $paid = ($this->job)();
    ($this->pay)($this->s->cashierA, $paid);
    $this->actingAs($this->s->managerA)->patch(route('repairs.status', $paid), ['status' => 'cancelled', 'from' => 'in_progress', 'remarks' => 'Customer withdrew'])->assertSessionHasErrors('status');
    expect($paid->fresh()->status_code)->toBe('in_progress')->and(($this->txn)($paid)->status)->toBe('open');

    $unpaid = ($this->job)();
    ($this->pay)($this->s->managerA, $unpaid, ['amount' => '1.00']);
    $free = ($this->job)();
    $this->actingAs($this->s->managerA)->post(route('repairs.charges.store', $free), ['kind' => 'additional', 'description' => 'Check', 'amount' => '10.00']);
    $this->patch(route('repairs.status', $free), ['status' => 'cancelled', 'from' => 'in_progress', 'remarks' => 'Customer withdrew'])->assertSessionHasNoErrors();

    $t = ($this->txn)($free);
    expect($t->status)->toBe('voided')->and($t->balance)->toBe('0.00')->and($t->void->reason)->toBe('Repair job cancelled')->and($free->fresh()->balance)->toBe('0.00');
    // A cancelled job takes no more money.
    ($this->pay)($this->s->cashierA, $free)->assertSessionHasErrors('amount');
});

it('bills a warranty claim at nothing', function () {
    $original = ($this->job)(['status_code' => 'released']);
    $warranty = app(WarrantyService::class)->issue($original, 30);

    $this->actingAs($this->s->cashierA)->post(route('warranties.claim', $warranty), ['branch_id' => $this->s->a->id, 'reported_problem' => 'Touch stopped again'])->assertSessionHasNoErrors();

    $claim = RepairJob::where('original_repair_job_id', $original->id)->firstOrFail();
    expect(($this->txn)($claim)->grand_total)->toBe('0.00')->and($claim->balance)->toBe('0.00');
    ($this->pay)($this->s->cashierA, $claim, ['amount' => '1.00'])->assertSessionHasErrors('amount');
});

it('shows payments, the bill link and what the user may do on the job page', function () {
    $job = ($this->job)();
    ($this->pay)($this->s->cashierA, $job);

    $this->get(route('repairs.show', $job))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('payments', 1)->where('payments.0.amount', '400.00')->where('payments.0.kind', 'down_payment')
        ->where('transaction.number', ($this->txn)($job)->transaction_number)->where('transaction.can_open', true)
        ->where('totals.down_payment', '400.00')->where('totals.balance', '600.00')->has('paymentMethods', 4)->where('can.takePayment', true));

    // The technician sees the bill's state but cannot take money.
    $this->actingAs($this->s->technicianA)->get(route('repairs.show', $job))->assertInertia(fn (Assert $page) => $page
        ->where('can.takePayment', false)->has('paymentMethods', 0)->where('transaction.can_open', false));
});

it('shows the down payment fields on the intake form only to those who can take payments', function () {
    $this->actingAs($this->s->cashierA)->get(route('repairs.create'))->assertInertia(fn (Assert $page) => $page->where('canTakePayment', true)->has('paymentMethods', 4));
    $this->actingAs($this->s->technicianA)->get(route('repairs.create'))->assertStatus(403);
});
