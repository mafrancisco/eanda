<?php

use Illuminate\Support\Facades\Hash;

beforeEach(function () {
    $this->s = scenario();
});

it('lets an employee update their own name and contact details only', function () {
    $user = $this->s->cashierA;

    $this->actingAs($user)->patch(route('profile.update'), [
        'name' => 'Updated Name', 'email' => 'updated@example.test', 'phone' => '0999', 'username' => 'hacker',
    ])->assertSessionHasNoErrors()->assertRedirect(route('profile.edit'));

    $user->refresh();
    expect($user->name)->toBe('Updated Name')
        ->and($user->email)->toBe('updated@example.test')
        ->and($user->username)->not->toBe('hacker');
});

it('allows an empty email', function () {
    $this->actingAs($this->s->cashierA)->patch(route('profile.update'), ['name' => 'X', 'email' => '', 'phone' => null])
        ->assertSessionHasNoErrors();

    expect($this->s->cashierA->fresh()->email)->toBeNull();
});

it('changes the password from the security page', function () {
    $this->actingAs($this->s->cashierA)->put(route('user-password.update'), [
        'current_password' => 'password',
        'password' => 'new-password-1',
        'password_confirmation' => 'new-password-1',
    ])->assertSessionHasNoErrors();

    expect(Hash::check('new-password-1', $this->s->cashierA->fresh()->password))->toBeTrue();
});

it('renders the dashboard for every role', function (string $who) {
    $this->actingAs($this->s->{$who})->get(route('dashboard'))->assertOk();
})->with(['superAdmin', 'owner', 'managerA', 'cashierA', 'technicianA', 'inventoryA']);
