<?php

use App\Models\AuditLog;
use App\Models\Branch;
use App\Services\SettingsService;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->s = scenario();
});

function branchPayload(array $overrides = []): array
{
    return array_merge([
        'code' => 'cbu',
        'name' => 'Cebu',
        'address' => 'Colon St, Cebu City',
        'phone' => '0917 000 0000',
        'email' => 'cebu@example.test',
        'manager_id' => null,
        'receipt_footer' => 'Cebu footer',
        'operating_hours' => null,
    ], $overrides);
}

it('lets the owner create a branch with an uppercase unique code and audits it', function () {
    $this->actingAs($this->s->owner)->post(route('admin.branches.store'), branchPayload(['manager_id' => $this->s->managerA->id]))
        ->assertRedirect(route('admin.branches.index'));

    $branch = Branch::where('code', 'CBU')->firstOrFail();
    expect($branch->organization_id)->toBe($this->s->organization->id)
        ->and($branch->manager_id)->toBe($this->s->managerA->id)
        ->and($this->s->managerA->branches()->whereKey($branch->id)->exists())->toBeTrue()
        ->and(app(SettingsService::class)->branch($branch)['receipt_footer'])->toBe('Cebu footer')
        ->and(AuditLog::where('event', 'branch.created')->where('auditable_id', $branch->id)->exists())->toBeTrue();

    $this->post(route('admin.branches.store'), branchPayload())->assertSessionHasErrors('code');
});

it('rejects a manager who does not have the Branch Manager role', function () {
    $this->actingAs($this->s->owner)
        ->post(route('admin.branches.store'), branchPayload(['manager_id' => $this->s->cashierA->id]))
        ->assertSessionHasErrors('manager_id');
});

it('validates operating hours', function () {
    $hours = array_fill_keys(['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'], ['open' => true, 'from' => '18:00', 'to' => '09:00']);

    $this->actingAs($this->s->owner)
        ->post(route('admin.branches.store'), branchPayload(['operating_hours' => $hours]))
        ->assertSessionHasErrors('operating_hours.mon.to');
});

it('forbids branch creation for managers and staff', function (string $who) {
    $this->actingAs($this->s->{$who})->post(route('admin.branches.store'), branchPayload())->assertForbidden();
})->with(['managerA', 'cashierA', 'technicianA', 'inventoryA']);

it('lists only assigned branches for a manager', function () {
    $this->actingAs($this->s->managerA)->get(route('admin.branches.index'))
        ->assertInertia(fn (Assert $page) => $page->component('admin/branches/Index')
            ->has('branches.data', 1)
            ->where('branches.data.0.code', 'AAA'));
});

it('hides other branches from a manager with 404', function () {
    $this->actingAs($this->s->managerA)->get(route('admin.branches.edit', $this->s->b))->assertNotFound();
    $this->put(route('admin.branches.update', $this->s->b), branchPayload())->assertNotFound();
});

it('lets a manager change only contact details and settings of their branch', function () {
    $this->actingAs($this->s->managerA)->put(route('admin.branches.update', $this->s->a), branchPayload([
        'code' => 'ZZZ', 'name' => 'Renamed', 'phone' => '0999 111 2222',
    ]))->assertRedirect();

    $branch = $this->s->a->fresh();
    expect($branch->code)->toBe('AAA')
        ->and($branch->name)->toBe('Alpha')
        ->and($branch->phone)->toBe('0999 111 2222');
});

it('requires a reason to deactivate and keeps one branch active', function () {
    $this->actingAs($this->s->owner)
        ->patch(route('admin.branches.status', $this->s->b), ['is_active' => false])
        ->assertSessionHasErrors('reason');

    $this->patch(route('admin.branches.status', $this->s->b), ['is_active' => false, 'reason' => 'Closed for renovation'])->assertRedirect();
    expect($this->s->b->fresh()->is_active)->toBeFalse()
        ->and(AuditLog::where('event', 'branch.deactivated')->value('reason'))->toBe('Closed for renovation');

    $this->patch(route('admin.branches.status', $this->s->a), ['is_active' => false, 'reason' => 'x'])
        ->assertSessionHasErrors('is_active');
});

it('does not expose branches of another organization', function () {
    $foreign = Branch::factory()->create();

    $this->actingAs($this->s->superAdmin)->get(route('admin.branches.edit', $foreign))->assertNotFound();
});
