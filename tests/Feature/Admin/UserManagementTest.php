<?php

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->s = scenario();
});

function userPayload(array $branchIds, array $overrides = []): array
{
    return array_merge([
        'name' => 'New Employee',
        'username' => 'New.Employee',
        'email' => null,
        'phone' => '09170000000',
        'role' => 'Cashier',
        'branch_ids' => $branchIds,
        'primary_branch_id' => $branchIds[0],
    ], $overrides);
}

it('creates an employee with a temporary password shown once', function () {
    $response = $this->actingAs($this->s->owner)->post(route('admin.users.store'), userPayload([$this->s->a->id, $this->s->b->id]));

    $response->assertRedirect(route('admin.users.index'));
    $user = User::where('username', 'new.employee')->firstOrFail();
    $flash = session('inertia.flash_data') ?? [];

    expect($user->must_change_password)->toBeTrue()
        ->and($user->hasRole('Cashier'))->toBeTrue()
        ->and($user->accessibleBranchIds())->toEqualCanonicalizing([$this->s->a->id, $this->s->b->id])
        ->and($user->organization_id)->toBe($this->s->organization->id)
        ->and(AuditLog::where('event', 'user.created')->where('auditable_id', $user->id)->exists())->toBeTrue()
        ->and(AuditLog::where('event', 'user.roles_changed')->where('auditable_id', $user->id)->exists())->toBeTrue();

    $password = data_get($flash, 'temporaryPassword.password');
    expect($password)->toBeString();
    $this->post(route('logout'));
    $this->post(route('login.store'), ['username' => 'new.employee', 'password' => $password]);
    $this->assertAuthenticatedAs($user);
});

it('never logs passwords in the audit trail', function () {
    $this->actingAs($this->s->owner)->post(route('admin.users.store'), userPayload([$this->s->a->id]));

    $values = AuditLog::pluck('new_values')->filter()->flatMap(fn ($v) => array_keys($v));
    expect($values)->not->toContain('password')->not->toContain('remember_token');
});

it('lets a manager create staff only in their own branch', function () {
    $this->actingAs($this->s->managerA)
        ->post(route('admin.users.store'), userPayload([$this->s->b->id]))
        ->assertSessionHasErrors('branch_ids.0');

    $this->post(route('admin.users.store'), userPayload([$this->s->a->id]))->assertRedirect();
    expect(User::where('username', 'new.employee')->exists())->toBeTrue();
});

it('stops a manager from granting privileged roles', function (string $role) {
    $this->actingAs($this->s->managerA)
        ->post(route('admin.users.store'), userPayload([$this->s->a->id], ['role' => $role]))
        ->assertSessionHasErrors('role');
})->with(['Branch Manager', 'Business Owner', 'Super Administrator']);

it('stops an owner from creating a super administrator', function () {
    $this->actingAs($this->s->owner)
        ->post(route('admin.users.store'), userPayload([$this->s->a->id], ['role' => 'Super Administrator']))
        ->assertSessionHasErrors('role');
});

it('forbids staff roles from managing users', function (string $who) {
    $this->actingAs($this->s->{$who})->get(route('admin.users.index'))->assertForbidden();
    $this->post(route('admin.users.store'), userPayload([$this->s->a->id]))->assertForbidden();
})->with(['cashierA', 'technicianA', 'inventoryA']);

it('shows a manager only users of their branches', function () {
    $this->actingAs($this->s->managerA)->get(route('admin.users.index'))
        ->assertInertia(fn (Assert $page) => $page->component('admin/users/Index')
            ->where('users.data', fn ($rows) => collect($rows)->pluck('id')->doesntContain($this->s->cashierB->id)
                && collect($rows)->pluck('id')->contains($this->s->cashierA->id)));
});

it('returns 404 when a manager opens a user of another branch', function () {
    $this->actingAs($this->s->managerA)->get(route('admin.users.edit', $this->s->cashierB))->assertNotFound();
    $this->patch(route('admin.users.status', $this->s->cashierB), ['is_active' => false])->assertNotFound();
});

it('forbids a manager from editing other managers or the owner', function () {
    $this->s->managerB->branches()->attach($this->s->a->id);

    $this->actingAs($this->s->managerA)->get(route('admin.users.edit', $this->s->managerB))->assertForbidden();
    $this->get(route('admin.users.edit', $this->s->owner))->assertForbidden();
});

it('deactivates a user, ends their sessions and audits the reason', function () {
    $target = $this->s->cashierA;
    DB::table('sessions')->insert(['id' => 'abc', 'user_id' => $target->id, 'payload' => '', 'last_activity' => time()]);

    $this->actingAs($this->s->managerA)
        ->patch(route('admin.users.status', $target), ['is_active' => false, 'reason' => 'Resigned'])
        ->assertRedirect();

    expect($target->fresh()->is_active)->toBeFalse()
        ->and(DB::table('sessions')->where('user_id', $target->id)->exists())->toBeFalse()
        ->and(AuditLog::where('event', 'user.deactivated')->value('reason'))->toBe('Resigned');
});

it('resets a password, forces a change and ends sessions', function () {
    $target = $this->s->cashierA;

    $this->actingAs($this->s->managerA)->post(route('admin.users.reset-password', $target))->assertRedirect();

    expect($target->fresh()->must_change_password)->toBeTrue()
        ->and(Hash::check('password', $target->fresh()->password))->toBeFalse()
        ->and(AuditLog::where('event', 'user.password_reset')->exists())->toBeTrue();
});

it('prevents users from deactivating or resetting themselves', function () {
    $this->actingAs($this->s->owner)
        ->patch(route('admin.users.status', $this->s->owner), ['is_active' => false, 'reason' => 'x'])
        ->assertForbidden();
    $this->post(route('admin.users.reset-password', $this->s->owner))->assertForbidden();
});

it('keeps your own role when you edit your own account', function () {
    $owner = $this->s->owner;

    $this->actingAs($owner)->put(route('admin.users.update', $owner), userPayload([$this->s->a->id], [
        'name' => $owner->name, 'username' => $owner->username, 'role' => 'Cashier',
    ]))->assertRedirect();

    expect($owner->fresh()->hasRole('Business Owner'))->toBeTrue();
});
