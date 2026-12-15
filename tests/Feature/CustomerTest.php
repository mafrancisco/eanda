<?php

use App\Models\Customer;
use App\Models\RepairJob;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->s = scenario();
    $this->payload = ['full_name' => 'Maria Santos', 'phone' => '0917-123-4567', 'email' => 'maria@example.test'];
});

function makeCustomer(object $s, array $attrs = []): Customer
{
    return Customer::factory()->create(['organization_id' => $s->organization->id, ...$attrs]);
}

it('registers a customer with a generated code and normalized phone', function () {
    $this->actingAs($this->s->cashierA)->post(route('customers.store'), $this->payload)
        ->assertRedirect();

    $customer = Customer::firstOrFail();
    expect($customer->customer_code)->toBe('C-000001')
        ->and($customer->phone_normalized)->toBe('09171234567')
        ->and($customer->created_by)->toBe($this->s->cashierA->id)
        ->and($customer->organization_id)->toBe($this->s->organization->id);
});

it('numbers customers in sequence', function () {
    $this->actingAs($this->s->cashierA)->post(route('customers.store'), $this->payload);
    $this->actingAs($this->s->cashierA)->post(route('customers.store'), ['full_name' => 'Juan Cruz', 'phone' => '09181112222']);

    expect(Customer::orderBy('id')->pluck('customer_code')->all())->toBe(['C-000001', 'C-000002']);
});

it('validates required fields and phone format', function () {
    $this->actingAs($this->s->cashierA)->post(route('customers.store'), ['full_name' => '', 'phone' => 'abc'])
        ->assertSessionHasErrors(['full_name', 'phone']);

    $this->actingAs($this->s->cashierA)->post(route('customers.store'), ['full_name' => 'A', 'phone' => '12-3'])
        ->assertSessionHasErrors('phone');
});

it('warns about a duplicate phone number and saves only when confirmed', function () {
    makeCustomer($this->s, ['phone' => '09171234567', 'phone_normalized' => '09171234567']);

    $this->actingAs($this->s->cashierA)->post(route('customers.store'), $this->payload)
        ->assertSessionHasErrors('confirm_duplicate');
    expect(Customer::count())->toBe(1);

    $this->actingAs($this->s->cashierA)->post(route('customers.store'), $this->payload + ['confirm_duplicate' => true])
        ->assertSessionHasNoErrors();
    expect(Customer::count())->toBe(2);
});

it('lists duplicate matches for the form without matching other organizations', function () {
    makeCustomer($this->s, ['full_name' => 'Existing One', 'phone_normalized' => '09171234567']);
    Customer::factory()->create(['phone_normalized' => '09171234567']);

    $this->actingAs($this->s->cashierA)->getJson(route('customers.duplicates', ['phone' => '+63 917 123 4567']))
        ->assertOk()
        ->assertJsonCount(1, 'duplicates')
        ->assertJsonPath('duplicates.0.full_name', 'Existing One');
});

it('updates a customer and only warns when the phone changes to a duplicate', function () {
    $customer = makeCustomer($this->s, ['phone' => '09170000001', 'phone_normalized' => '09170000001']);
    makeCustomer($this->s, ['phone' => '09170000002', 'phone_normalized' => '09170000002']);

    $this->actingAs($this->s->managerA)->put(route('customers.update', $customer), ['full_name' => 'Renamed', 'phone' => '09170000001'])
        ->assertSessionHasNoErrors();
    expect($customer->fresh()->full_name)->toBe('Renamed');

    $this->actingAs($this->s->managerA)->put(route('customers.update', $customer), ['full_name' => 'Renamed', 'phone' => '0917 000 0002'])
        ->assertSessionHasErrors('confirm_duplicate');
    expect($customer->fresh()->phone_normalized)->toBe('09170000001');
});

it('searches by name, code and any phone format', function () {
    makeCustomer($this->s, ['full_name' => 'Ana Reyes', 'phone_normalized' => '09175550001']);
    makeCustomer($this->s, ['full_name' => 'Ben Lim', 'phone_normalized' => '09189990002']);

    foreach (['Reyes', '917 555', '+63917555'] as $term) {
        $this->actingAs($this->s->cashierA)->get(route('customers.index', ['search' => $term]))
            ->assertInertia(fn (Assert $page) => $page->has('customers.data', 1)->where('customers.data.0.full_name', 'Ana Reyes'));
    }
});

it('flags repeat customers by repair count', function () {
    $repeat = makeCustomer($this->s);
    RepairJob::factory()->count(2)->create(['branch_id' => $this->s->a->id, 'customer_id' => $repeat->id]);
    $single = makeCustomer($this->s);
    RepairJob::factory()->create(['branch_id' => $this->s->a->id, 'customer_id' => $single->id]);

    $this->actingAs($this->s->owner)->get(route('customers.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('customers.data', fn ($rows) => collect($rows)->firstWhere('id', $repeat->id)['is_repeat'] === true
                && collect($rows)->firstWhere('id', $single->id)['is_repeat'] === false));
});

it('shows the profile with repair history and devices', function () {
    $customer = makeCustomer($this->s);
    RepairJob::factory()->create(['branch_id' => $this->s->a->id, 'customer_id' => $customer->id]);

    $this->actingAs($this->s->technicianA)->get(route('customers.show', $customer))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('customers/Show')
            ->has('repairs', 1)->has('devices', 1)->where('can.update', false));
});

it('applies the role matrix', function () {
    $customer = makeCustomer($this->s);

    // Technician: view only.
    $this->actingAs($this->s->technicianA)->get(route('customers.index'))->assertOk();
    $this->actingAs($this->s->technicianA)->post(route('customers.store'), $this->payload)->assertForbidden();
    $this->actingAs($this->s->technicianA)->put(route('customers.update', $customer), $this->payload)->assertForbidden();

    // Inventory staff: no access.
    $this->actingAs($this->s->inventoryA)->get(route('customers.index'))->assertForbidden();

    // Cashier and manager cannot delete.
    $this->actingAs($this->s->cashierA)->delete(route('customers.destroy', $customer))->assertForbidden();
    $this->actingAs($this->s->managerA)->delete(route('customers.destroy', $customer))->assertForbidden();
    expect(Customer::count())->toBe(1);
});

it('deletes a customer without repair history but blocks one with history', function () {
    $clean = makeCustomer($this->s);
    $withHistory = makeCustomer($this->s);
    RepairJob::factory()->create(['branch_id' => $this->s->a->id, 'customer_id' => $withHistory->id]);

    $this->actingAs($this->s->owner)->delete(route('customers.destroy', $clean))->assertRedirect(route('customers.index'));
    expect(Customer::find($clean->id))->toBeNull();

    $this->actingAs($this->s->owner)->delete(route('customers.destroy', $withHistory))->assertSessionHasErrors('delete');
    expect(Customer::find($withHistory->id))->not->toBeNull();
});

it('blocks delete even when the history is in a branch the user cannot see', function () {
    $customer = makeCustomer($this->s);
    RepairJob::factory()->create(['branch_id' => $this->s->b->id, 'customer_id' => $customer->id]);

    $this->actingAs($this->s->superAdmin)->delete(route('customers.destroy', $customer))->assertSessionHasErrors('delete');
});

it('returns 404 for customers of another organization', function () {
    $foreign = Customer::factory()->create();

    $this->actingAs($this->s->owner)->get(route('customers.show', $foreign))->assertNotFound();
    $this->actingAs($this->s->owner)->put(route('customers.update', $foreign), $this->payload)->assertNotFound();
    $this->actingAs($this->s->owner)->delete(route('customers.destroy', $foreign))->assertNotFound();
});

it('records customer changes in the audit trail', function () {
    $this->actingAs($this->s->cashierA)->post(route('customers.store'), $this->payload);

    $this->assertDatabaseHas('audit_logs', ['event' => 'customer.created', 'user_id' => $this->s->cashierA->id]);
});
