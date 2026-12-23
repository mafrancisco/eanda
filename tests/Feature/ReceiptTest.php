<?php

use App\Enums\MovementType;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CashDrawerService;
use App\Services\InventoryService;
use App\Services\SettingsService;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    $this->s = scenario();
    $this->org = $this->s->organization->id;
    $this->s->organization->update(['name' => 'FixPoint', 'timezone' => 'UTC']);
    $this->product = Product::factory()->create(['organization_id' => $this->org, 'name' => 'Galaxy screen', 'sku' => 'SCR-1', 'selling_price' => '250.00']);
    $this->customer = Customer::factory()->create(['organization_id' => $this->org, 'full_name' => 'Maria Santos']);
    app(InventoryService::class)->move($this->s->managerA, $this->s->a, $this->product, MovementType::PurchaseReceipt, 10, $this->s->a, '100.00');
    $this->method = fn (string $code) => PaymentMethod::withoutGlobalScopes()->where('organization_id', $this->org)->where('code', $code)->firstOrFail();
    app(CashDrawerService::class)->open($this->s->cashierA, $this->s->a, '500.00');
    $this->sale = function (array $o = []) {
        $this->actingAs($this->s->cashierA)->post(route('pos.checkout'), [
            'branch_id' => $this->s->a->id, 'customer_id' => $this->customer->id,
            'items' => [['type' => 'product', 'id' => $this->product->id, 'quantity' => 2]],
            'payments' => [['payment_method_id' => ($this->method)('cash')->id, 'amount' => '500.00', 'tendered' => '600.00']], ...$o,
        ])->assertSessionHasNoErrors();

        return Transaction::withoutGlobalScopes()->latest('id')->firstOrFail();
    };
});

it('prints a receipt with the sale, the payment and the change', function () {
    $t = ($this->sale)();

    $html = $this->get(route('transactions.print', [$t, 'receipt']))->assertOk()->getContent();

    expect($html)->toContain('RECEIPT')->toContain($t->transaction_number)->toContain('Galaxy screen')->toContain('2 × ₱250.00')
        ->toContain('₱500.00')->toContain('Cash handed over')->toContain('₱600.00')->toContain('Change')->toContain('₱100.00')->toContain('FixPoint')
        ->toContain('<svg')->not->toContain('VOIDED')->not->toContain('Amount due');
    // The REPRINT mark is there for the page to reveal, but hidden on a first look.
    expect($html)->toMatch('/id="reprint-mark"[^>]*hidden/')
        // The mark has a class that sets display, so the page must keep hidden elements hidden (found in the Phase 6 screenshots).
        ->and($html)->toContain('[hidden] { display: none !important; }');
});

it('prints an invoice on A4 with the customer and the amount still due', function () {
    $t = ($this->sale)(['payments' => [['payment_method_id' => ($this->method)('cash')->id, 'amount' => '200.00']]]);

    $html = $this->get(route('transactions.print', [$t, 'invoice']))->assertOk()->getContent();

    expect($html)->toContain('INVOICE')->toContain('Maria Santos')->toContain('Amount due')->toContain('₱300.00')->toContain('size: A4');
    expect($this->get(route('transactions.print', [$t, 'receipt']))->getContent())->toContain('size: 80mm')->toContain('Balance');
});

it('prints at the size asked for and refuses an unknown size or document', function () {
    $t = ($this->sale)();

    expect($this->get(route('transactions.print', [$t, 'receipt', 'size' => '58mm']))->getContent())->toContain('size: 58mm')
        ->and($this->get(route('transactions.print', [$t, 'receipt', 'size' => 'a4']))->getContent())->toContain('size: A4');
    $this->get(route('transactions.print', [$t, 'receipt', 'size' => '100mm']))->assertStatus(422);
    $this->get(route('transactions.print', [$t, 'statement']))->assertNotFound();

    app(SettingsService::class)->update($this->s->organization, 'receipt', ['paper_size' => '58mm']);
    expect($this->get(route('transactions.print', [$t, 'receipt']))->getContent())->toContain('size: 58mm');
});

it('shows what was true on the day, even after the business details change', function () {
    app(SettingsService::class)->update($this->s->organization, 'receipt', ['footer' => 'Original footer text']);
    $t = ($this->sale)();

    $this->s->organization->update(['name' => 'New Name Corp']);
    app(SettingsService::class)->update($this->s->organization, 'receipt', ['footer' => 'Changed footer']);
    $this->s->a->update(['name' => 'Renamed Branch']);
    $this->customer->update(['full_name' => 'Maria Renamed']);

    $html = $this->get(route('transactions.print', [$t, 'invoice']))->getContent();

    expect($html)->toContain('FixPoint')->toContain('Original footer text')->toContain('Maria Santos')->not->toContain('New Name Corp')->not->toContain('Changed footer')
        ->not->toContain('Renamed Branch')->not->toContain('Maria Renamed');
});

it('marks the first real print as the original and later ones as reprints', function () {
    $t = ($this->sale)();

    $this->postJson(route('transactions.printed', $t))->assertOk()->assertJsonPath('reprint', false);
    expect($t->fresh()->first_printed_at)->not->toBeNull()->and($t->fresh()->reprint_count)->toBe(0);
    $this->assertDatabaseHas('audit_logs', ['event' => 'transaction.printed', 'auditable_id' => $t->id]);

    // Opening the page again shows the mark, and each real print is counted.
    expect($this->get(route('transactions.print', [$t, 'receipt']))->getContent())->not->toMatch('/id="reprint-mark"[^>]*hidden/');
    $this->postJson(route('transactions.printed', $t))->assertJsonPath('reprint', true);
    $this->postJson(route('transactions.printed', $t))->assertJsonPath('reprint', true);
    expect($t->fresh()->reprint_count)->toBe(2);
    $this->assertDatabaseHas('audit_logs', ['event' => 'transaction.reprinted', 'auditable_id' => $t->id]);
});

it('lets only people with the reprint right print a copy', function () {
    $t = ($this->sale)();
    $this->postJson(route('transactions.printed', $t))->assertOk();

    Role::findByName('Cashier')->revokePermissionTo('transactions.reprint');
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $cashier = $this->s->cashierA->fresh();

    $this->actingAs($cashier)->get(route('transactions.print', [$t, 'receipt']))->assertForbidden();
    $this->postJson(route('transactions.printed', $t))->assertForbidden();
    $this->get(route('transactions.show', $t))->assertInertia(fn (Assert $page) => $page->where('can.print', false));

    // A manager can, and so can a cashier before anything was printed.
    $this->actingAs($this->s->managerA)->get(route('transactions.print', [$t, 'receipt']))->assertOk();
    $fresh = ($this->sale)();
    $this->actingAs($cashier)->get(route('transactions.print', [$fresh, 'receipt']))->assertOk();
});

it('keeps receipts to the people who may see the transaction', function () {
    $t = ($this->sale)();

    $this->actingAs($this->s->managerB)->get(route('transactions.print', [$t, 'receipt']))->assertNotFound();
    $this->postJson(route('transactions.printed', $t))->assertNotFound();
    $this->actingAs($this->s->technicianA)->get(route('transactions.print', [$t, 'receipt']))->assertForbidden();
    $this->actingAs($this->s->inventoryA)->get(route('transactions.print', [$t, 'receipt']))->assertForbidden();

    $other = User::factory()->create(['organization_id' => $this->org]);
    $other->assignRole('Cashier');
    $other->branches()->attach($this->s->a->id);
    $this->actingAs($other)->get(route('transactions.print', [$t, 'receipt']))->assertNotFound();
    $this->actingAs($this->s->managerA)->get(route('transactions.print', [$t, 'receipt']))->assertOk();
    auth()->logout();
    $this->get(route('transactions.print', [$t, 'receipt']))->assertRedirect();
});

it('shows tax on the receipt, and the discount with its reason', function () {
    app(SettingsService::class)->update($this->s->organization, 'sales', ['tax_rate' => '12.00', 'prices_tax_inclusive' => true]);
    $t = ($this->sale)(['discount' => ['mode' => 'percent', 'value' => '10'], 'payments' => [['payment_method_id' => ($this->method)('cash')->id, 'amount' => '450.00']]]);

    $html = $this->get(route('transactions.print', [$t, 'receipt']))->getContent();

    expect($html)->toContain('Discount')->toContain('− ₱50.00')->toContain('Tax (included)')->toContain('₱48.21')->toContain('₱450.00');
});

it('labels a voided or still-open bill and never claims it as final', function () {
    $t = ($this->sale)();
    $t->forceFill(['status' => 'voided'])->save();
    expect($this->get(route('transactions.print', [$t, 'receipt']))->getContent())->toContain('VOIDED');

    $t->forceFill(['status' => 'open'])->save();
    expect($this->get(route('transactions.print', [$t, 'receipt']))->getContent())->toContain('Not final');
});
