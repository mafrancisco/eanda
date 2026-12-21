<?php

use App\Models\CashDrawer;
use App\Models\CashMovement;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Refund;
use App\Support\Permissions;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    $this->s = scenario();
    $this->org = $this->s->organization->id;
    $this->drawer = function (array $o = []) {
        $id = DB::table('cash_drawers')->insertGetId([
            'organization_id' => $this->org, 'branch_id' => $this->s->a->id, 'cashier_id' => $this->s->cashierA->id,
            'business_date' => today(), 'opened_at' => now(), 'opening_balance' => '500.00', 'status' => 'open',
            'created_at' => now(), 'updated_at' => now(), ...$o,
        ]);

        return CashDrawer::withoutGlobalScopes()->findOrFail($id);
    };
});

it('gives every organization the standard payment methods and expense categories', function () {
    $methods = PaymentMethod::withoutGlobalScopes()->where('organization_id', $this->org)->orderBy('sort_order')->get();

    expect($methods->pluck('code')->all())->toBe(['cash', 'gcash', 'maya', 'bank_transfer'])
        ->and($methods->firstWhere('code', 'cash')->isCash())->toBeTrue()
        ->and($methods->firstWhere('code', 'cash')->requires_reference)->toBeFalse()
        ->and($methods->firstWhere('code', 'gcash')->requires_reference)->toBeTrue();
    expect(DB::table('expense_categories')->where('organization_id', $this->org)->count())->toBe(7);

    // A second organization has its own, so the same code can exist twice.
    $other = Organization::factory()->create();
    expect(PaymentMethod::withoutGlobalScopes()->where('organization_id', $other->id)->count())->toBe(4);
});

it('allows one open drawer per cashier and branch, and lets closed drawers pile up', function () {
    ($this->drawer)();

    expect(fn () => ($this->drawer)())->toThrow(QueryException::class);

    // Another cashier, or another branch, may open their own.
    ($this->drawer)(['cashier_id' => $this->s->managerA->id]);
    ($this->drawer)(['branch_id' => $this->s->b->id]);

    // Once closed, the same cashier can open again, and again.
    DB::table('cash_drawers')->where('cashier_id', $this->s->cashierA->id)->where('branch_id', $this->s->a->id)->update(['status' => 'closed']);
    ($this->drawer)();
    DB::table('cash_drawers')->where('cashier_id', $this->s->cashierA->id)->where('branch_id', $this->s->a->id)->where('status', 'open')->update(['status' => 'closed']);
    ($this->drawer)();

    expect(CashDrawer::withoutGlobalScopes()->where('cashier_id', $this->s->cashierA->id)->where('branch_id', $this->s->a->id)->count())->toBe(3);
});

it('never lets a cash movement be changed or deleted, in PHP or in the database', function () {
    $drawer = ($this->drawer)();
    $movement = new CashMovement;
    $movement->forceFill([
        'organization_id' => $this->org, 'branch_id' => $this->s->a->id, 'cash_drawer_id' => $drawer->id, 'type' => 'opening',
        'direction' => 'in', 'amount' => '500.00', 'created_by' => $this->s->cashierA->id,
    ])->save();

    expect(fn () => $movement->forceFill(['amount' => '1.00'])->save())->toThrow(LogicException::class)
        ->and(fn () => $movement->delete())->toThrow(LogicException::class)
        ->and(fn () => DB::table('cash_movements')->update(['amount' => '1.00']))->toThrow(QueryException::class, 'append-only')
        ->and(fn () => DB::table('cash_movements')->delete())->toThrow(QueryException::class, 'append-only')
        ->and(CashMovement::withoutGlobalScopes()->sole()->amount)->toBe('500.00');
});

it('rejects zero or negative money and unknown directions', function () {
    $drawer = ($this->drawer)();
    $row = fn (array $o) => [
        'organization_id' => $this->org, 'branch_id' => $this->s->a->id, 'cash_drawer_id' => $drawer->id, 'type' => 'cash_in',
        'direction' => 'in', 'amount' => '5.00', 'created_by' => $this->s->cashierA->id, ...$o,
    ];

    expect(fn () => DB::table('cash_movements')->insert($row(['amount' => '0.00'])))->toThrow(QueryException::class)
        ->and(fn () => DB::table('cash_movements')->insert($row(['amount' => '-5.00'])))->toThrow(QueryException::class)
        ->and(fn () => DB::table('cash_movements')->insert($row(['direction' => 'sideways'])))->toThrow(QueryException::class);
});

it('refuses to edit or delete a payment amount or a refund', function () {
    $payment = new Payment;
    $refund = new Refund;

    // The models guard before the database is reached, so no saved row is needed to prove the rule.
    $payment->exists = true;
    $payment->setRawAttributes(['id' => 1, 'amount' => '10.00', 'status' => 'posted'], true);
    $payment->amount = '99.00';
    expect(fn () => $payment->save())->toThrow(LogicException::class);

    $refund->exists = true;
    $refund->setRawAttributes(['id' => 1, 'amount' => '10.00'], true);
    $refund->amount = '99.00';
    expect(fn () => $refund->save())->toThrow(LogicException::class)->and(fn () => $refund->delete())->toThrow(LogicException::class);
});

it('gives the sales and cash permissions to the intended roles only', function () {
    $defaults = Permissions::roleDefaults();
    $sales = array_values(array_filter(Permissions::all(), fn ($p) => preg_match('/^(pos|transactions|payments|discounts|refunds|cash-drawer|cash-movements|expenses)\./', $p) === 1));
    $has = fn (string $role) => array_values(array_intersect($sales, $defaults[$role]));

    expect($sales)->toHaveCount(14)
        ->and($has('Business Owner'))->toBe($sales)
        ->and($has('Branch Manager'))->toBe($sales)
        ->and($has('Cashier'))->toBe(['pos.use', 'transactions.view', 'transactions.reprint', 'payments.accept', 'discounts.apply', 'cash-drawer.open-close', 'cash-movements.record', 'cash-drawer.view-variance', 'expenses.record'])
        ->and($has('Inventory Staff'))->toBe(['expenses.record'])
        ->and($has('Technician'))->toBe([]);
    // Cashiers can never void, refund, override a discount limit or reconcile.
    expect($has('Cashier'))->not->toContain('transactions.void', 'refunds.process', 'discounts.override-limit', 'cash-drawer.reconcile', 'expenses.approve');
});

it('links repair jobs, repair lines and transactions both ways in the schema', function () {
    expect(Schema::hasColumn('transactions', 'repair_job_id'))->toBeTrue();
    $keys = collect(DB::select("SELECT TABLE_NAME t, COLUMN_NAME c FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL AND COLUMN_NAME IN ('transaction_id', 'transaction_item_id')"))
        ->map(fn ($r) => "{$r->t}.{$r->c}")->all();

    expect($keys)->toContain('repair_jobs.transaction_id', 'repair_parts.transaction_item_id', 'repair_labor.transaction_item_id', 'payments.transaction_id', 'transaction_items.transaction_id');
});
