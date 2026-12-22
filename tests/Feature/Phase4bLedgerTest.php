<?php

/**
 * Phase 4b review (task 4b.11). Runs sales, payments, refunds, voids, expenses and repair billing
 * through the real screens, then checks that the money adds up everywhere it is written down:
 * each transaction against its payments and refunds, each drawer against its cash ledger.
 */

use App\Enums\MovementType;
use App\Models\Branch;
use App\Models\CashDrawer;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Organization;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\RepairJob;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CashDrawerService;
use App\Services\InventoryService;
use App\Services\RepairBilling;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->s = scenario();
    $this->org = $this->s->organization->id;
    $this->product = Product::factory()->create(['organization_id' => $this->org, 'selling_price' => '250.00']);
    $this->customer = Customer::factory()->create(['organization_id' => $this->org]);
    $this->method = fn (string $code) => PaymentMethod::withoutGlobalScopes()->where('organization_id', $this->org)->where('code', $code)->firstOrFail();
    app(InventoryService::class)->move($this->s->managerA, $this->s->a, $this->product, MovementType::PurchaseReceipt, 50, $this->s->a, '100.00');
    $this->drawers = app(CashDrawerService::class);
});

/** Every number a transaction keeps must agree with the rows behind it. */
function expectMoneyToAddUp(): void
{
    foreach (Transaction::withoutGlobalScopes()->get() as $t) {
        $paid = Money::of((string) DB::table('payments')->where('transaction_id', $t->id)->sum('amount'));
        $refunded = Money::of((string) DB::table('refunds')->where('transaction_id', $t->id)->sum('amount'));
        $returned = Money::of((string) DB::table('refund_items')->join('refunds', 'refunds.id', '=', 'refund_items.refund_id')->where('refunds.transaction_id', $t->id)->sum('refund_items.amount'));

        expect($t->amount_paid)->toBe((string) $paid, "{$t->transaction_number} amount_paid")
            ->and($t->refunded_total)->toBe((string) $refunded, "{$t->transaction_number} refunded_total")
            ->and($t->returned_total)->toBe((string) $returned, "{$t->transaction_number} returned_total")
            ->and(Money::of((string) $t->amount_paid)->compare((string) $t->refunded_total))->toBeGreaterThanOrEqual(0)
            ->and($t->balance)->toBe($t->status === 'voided' ? '0.00' : (string) $t->owing(), "{$t->transaction_number} balance");

        // Lines add up to the total, and the total to what the cashier was shown.
        if ($t->status !== 'open') {
            $lines = Money::of((string) DB::table('transaction_items')->where('transaction_id', $t->id)->sum('line_total'));
            expect((string) $lines)->toBe($t->grand_total, "{$t->transaction_number} lines");
        }
    }

    // A drawer holds exactly what its ledger says: cash in, less cash out.
    $service = app(CashDrawerService::class);
    foreach (CashDrawer::withoutGlobalScopes()->get() as $d) {
        $cashIn = Money::of((string) DB::table('payments')->where('cash_drawer_id', $d->id)->sum('amount'));
        $cashRefunds = Money::of((string) DB::table('refunds')->where('cash_drawer_id', $d->id)->sum('amount'));
        $cashExpenses = Money::of((string) DB::table('expenses')->where('cash_drawer_id', $d->id)->sum('amount'));
        $manual = Money::of((string) DB::table('cash_movements')->where('cash_drawer_id', $d->id)->whereIn('type', ['cash_in', 'adjustment'])->sum('amount'))
            ->sub((string) DB::table('cash_movements')->where('cash_drawer_id', $d->id)->where('type', 'cash_out')->sum('amount'));
        // A voided expense keeps its original cash-out line and adds an adjustment putting the money back.
        $expected = Money::of((string) $d->opening_balance)->add($cashIn)->sub($cashRefunds)->sub($cashExpenses)->add($manual);
        expect((string) $service->expected($d))->toBe((string) $expected, "drawer {$d->id}");
    }

    test()->artisan('inventory:reconcile')->assertSuccessful();
}

it('keeps every transaction and drawer consistent through a busy day', function () {
    $drawer = $this->drawers->open($this->s->cashierA, $this->s->a, '1000.00');
    $managerDrawer = $this->drawers->open($this->s->managerA, $this->s->a, '2000.00');
    $cash = ($this->method)('cash')->id;
    $gcash = ($this->method)('gcash')->id;
    $sell = fn (int $qty, array $payments, array $o = []) => $this->actingAs($this->s->cashierA)->post(route('pos.checkout'), [
        'branch_id' => $this->s->a->id, 'customer_id' => $this->customer->id, 'items' => [['type' => 'product', 'id' => $this->product->id, 'quantity' => $qty]], 'payments' => $payments, ...$o,
    ])->assertSessionHasNoErrors();

    // A cash sale with change, a split sale, a sale on account, a discounted sale, a tax-free charge.
    $sell(2, [['payment_method_id' => $cash, 'amount' => '500.00', 'tendered' => '600.00']]);
    $sell(3, [['payment_method_id' => $cash, 'amount' => '300.00'], ['payment_method_id' => $gcash, 'amount' => '450.00', 'reference_no' => 'GC-1']]);
    $sell(4, []);
    $sell(2, [['payment_method_id' => $cash, 'amount' => '450.00']], ['discount' => ['mode' => 'percent', 'value' => '10']]);
    [$a, $b, $account, $discounted] = Transaction::withoutGlobalScopes()->orderBy('id')->get()->all();
    expectMoneyToAddUp();

    // A later payment on the account sale, then returns, a void and an expense.
    $this->post(route('transactions.payments.store', $account), ['payment_method_id' => $cash, 'amount' => '400.00', 'tendered' => '400.00'])->assertSessionHasNoErrors();
    $this->post(route('transactions.payments.store', $account), ['payment_method_id' => $gcash, 'amount' => '600.00', 'reference_no' => 'GC-2'])->assertSessionHasNoErrors();
    $this->actingAs($this->s->managerA);
    $this->post(route('transactions.refund', $b), ['reason' => 'Wrong part', 'items' => [$b->items->sole()->id => ['quantity' => 1]], 'authorizer' => ['password' => 'password']])->assertSessionHasNoErrors();
    $this->post(route('transactions.void', $discounted), ['reason' => 'Mistake', 'stock_disposition' => 'restock', 'authorizer' => ['password' => 'password']])->assertSessionHasNoErrors();
    $this->post(route('expenses.store'), ['branch_id' => $this->s->a->id, 'expense_category_id' => ExpenseCategory::withoutGlobalScopes()->where('organization_id', $this->org)->value('id'), 'amount' => '150.00', 'expense_date' => today()->toDateString(), 'payee' => 'Hardware', 'payment_method_id' => $cash])->assertSessionHasNoErrors();
    $expense = Expense::withoutGlobalScopes()->sole();
    $this->post(route('expenses.void', $expense), ['reason' => 'Entered twice'])->assertSessionHasNoErrors();
    $this->post(route('cash-drawers.movements.store', $managerDrawer), ['direction' => 'out', 'amount' => '75.00', 'reason' => 'Bank drop'])->assertSessionHasNoErrors();
    expectMoneyToAddUp();

    // A repair billed and paid, then its bill shrinks and the excess is handed back.
    $job = RepairJob::factory()->create(['branch_id' => $this->s->a->id, 'received_by' => $this->s->cashierA->id, 'status_code' => 'in_progress', 'estimated_cost' => '800.00']);
    app(RepairBilling::class)->takePayment($this->s->cashierA, $job, ($this->method)('gcash'), '800.00', null, 'GC-9');
    $this->post(route('repairs.charges.store', $job), ['kind' => 'additional', 'description' => 'Labor', 'amount' => '500.00'])->assertSessionHasNoErrors();
    $repair = Transaction::withoutGlobalScopes()->where('repair_job_id', $job->id)->firstOrFail();
    $this->post(route('transactions.refund', $repair), ['reason' => 'Bill came to less', 'overpayment' => '300.00', 'authorizer' => ['password' => 'password']])->assertSessionHasNoErrors();
    expectMoneyToAddUp();

    // Close both drawers and reconcile: the counted cash is whatever the ledger said.
    $this->actingAs($this->s->cashierA);
    $this->post(route('cash-drawers.close', $drawer), ['counted_cash' => (string) $this->drawers->expected($drawer), 'close_note' => null])->assertSessionHasNoErrors();
    expect($drawer->fresh()->variance)->toBe('0.00')->and($drawer->fresh()->status)->toBe('closed');
    expectMoneyToAddUp();
});

it('keeps every sales screen and action inside the organization', function () {
    $other = Organization::factory()->create();
    $branch = Branch::factory()->for($other)->create();
    $manager = User::factory()->create(['organization_id' => $other->id]);
    $manager->assignRole('Branch Manager');
    $manager->branches()->attach($branch->id);
    $theirDrawer = $this->drawers->open($manager, $branch, '100.00');

    $product = Product::factory()->create(['organization_id' => $other->id, 'selling_price' => '10.00']);
    app(InventoryService::class)->move($manager, $branch, $product, MovementType::PurchaseReceipt, 5, $branch, '1.00');
    $this->actingAs($manager)->post(route('pos.checkout'), [
        'branch_id' => $branch->id, 'items' => [['type' => 'product', 'id' => $product->id, 'quantity' => 1]],
        'payments' => [['payment_method_id' => PaymentMethod::withoutGlobalScopes()->where('organization_id', $other->id)->where('code', 'cash')->value('id'), 'amount' => '10.00']],
    ])->assertSessionHasNoErrors();
    $theirs = Transaction::withoutGlobalScopes()->where('organization_id', $other->id)->sole();
    $theirExpense = new Expense;
    $theirExpense->forceFill([
        'organization_id' => $other->id, 'branch_id' => $branch->id, 'expense_number' => 'X-EX-1', 'expense_category_id' => ExpenseCategory::withoutGlobalScopes()->where('organization_id', $other->id)->value('id'),
        'amount' => '5.00', 'expense_date' => today(), 'payee' => 'Them', 'payment_method_id' => PaymentMethod::withoutGlobalScopes()->where('organization_id', $other->id)->value('id'), 'status' => 'posted', 'created_by' => $manager->id,
    ])->save();

    // The owner here is an all-branch user, which makes this the strongest test.
    $this->actingAs($this->s->owner);
    foreach ([
        ['get', route('transactions.show', $theirs)], ['get', route('transactions.print', [$theirs, 'receipt'])], ['post', route('transactions.printed', $theirs)],
        ['post', route('transactions.payments.store', $theirs)], ['post', route('transactions.void', $theirs)], ['post', route('transactions.refund', $theirs)],
        ['get', route('cash-drawers.show', $theirDrawer)], ['post', route('cash-drawers.close', $theirDrawer)], ['post', route('cash-drawers.reconcile', $theirDrawer)],
        ['post', route('cash-drawers.movements.store', $theirDrawer)], ['get', route('expenses.receipt', $theirExpense)], ['post', route('expenses.void', $theirExpense)],
    ] as [$method, $url]) {
        $this->{$method}($url)->assertNotFound();
    }

    $this->get(route('transactions.index'))->assertInertia(fn ($page) => $page->where('transactions.total', 0));
    $this->get(route('balances.index'))->assertInertia(fn ($page) => $page->where('summary.count', 0));
    $this->get(route('cash-drawers.index'))->assertInertia(fn ($page) => $page->where('drawers.total', 0));
    $this->get(route('expenses.index'))->assertInertia(fn ($page) => $page->where('expenses.total', 0));
});
