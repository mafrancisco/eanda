<?php

use App\Models\AuditLog;
use App\Support\Permissions;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->s = scenario();
});

it('is restricted to the Super Administrator', function (string $who) {
    $this->actingAs($this->s->{$who})->get(route('admin.roles.index'))->assertForbidden();
})->with(['owner', 'managerA', 'cashierA']);

it('creates a custom role and grants it permissions', function () {
    $this->actingAs($this->s->superAdmin)->post(route('admin.roles.store'), [
        'name' => 'Auditor',
        'permissions' => ['audit.view', 'login-history.view'],
    ])->assertRedirect(route('admin.roles.index'));

    $role = Role::findByName('Auditor');
    expect($role->permissions->pluck('name')->sort()->values()->all())->toBe(['audit.view', 'login-history.view'])
        ->and(AuditLog::where('event', 'role.created')->exists())->toBeTrue();
});

it('rejects unknown permissions', function () {
    $this->actingAs($this->s->superAdmin)->post(route('admin.roles.store'), [
        'name' => 'Bad', 'permissions' => ['everything.forever'],
    ])->assertSessionHasErrors('permissions.0');
});

it('updates a system role and audits the change', function () {
    $role = Role::findByName('Cashier');

    $this->actingAs($this->s->superAdmin)->put(route('admin.roles.update', $role), [
        'name' => 'Cashier', 'permissions' => ['branches.view'],
    ])->assertRedirect();

    expect($this->s->cashierA->fresh()->can('branches.view'))->toBeTrue()
        ->and(AuditLog::where('event', 'role.updated')->exists())->toBeTrue();
});

it('protects system roles and the super administrator role', function () {
    $this->actingAs($this->s->superAdmin);

    $this->put(route('admin.roles.update', Role::findByName('Cashier')), ['name' => 'Till', 'permissions' => []])
        ->assertSessionHasErrors('name');
    $this->put(route('admin.roles.update', Role::findByName('Super Administrator')), ['name' => 'Super Administrator', 'permissions' => []])
        ->assertSessionHasErrors('permissions');
    $this->delete(route('admin.roles.destroy', Role::findByName('Technician')))->assertSessionHasErrors('role');

    expect(Role::findByName('Super Administrator')->permissions()->count())->toBe(count(Permissions::all()));
});

it('deletes a custom role only when it has no users', function () {
    $role = Role::create(['name' => 'Temp', 'guard_name' => 'web']);
    $this->s->cashierA->assignRole($role);

    $this->actingAs($this->s->superAdmin)->delete(route('admin.roles.destroy', $role))->assertSessionHasErrors('role');

    $this->s->cashierA->removeRole($role);
    $this->delete(route('admin.roles.destroy', $role))->assertRedirect();
    expect(Role::where('name', 'Temp')->exists())->toBeFalse();
});
