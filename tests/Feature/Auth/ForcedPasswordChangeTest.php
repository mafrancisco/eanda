<?php

beforeEach(function () {
    $this->s = scenario();
    $this->user = $this->s->cashierA;
    $this->user->forceFill(['must_change_password' => true])->save();
});

it('sends users with a temporary password to the change page', function () {
    $this->actingAs($this->user)->get(route('dashboard'))->assertRedirect(route('password.change'));
    $this->get(route('admin.branches.index'))->assertRedirect(route('password.change'));
});

it('requires the current password and a new, different password', function () {
    $this->actingAs($this->user)->put(route('password.change.update'), [
        'current_password' => 'password',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertSessionHasErrors('password');

    $this->put(route('password.change.update'), [
        'current_password' => 'nope',
        'password' => 'new-secret-123',
        'password_confirmation' => 'new-secret-123',
    ])->assertSessionHasErrors('current_password');
});

it('clears the flag after a successful change', function () {
    $this->actingAs($this->user)->put(route('password.change.update'), [
        'current_password' => 'password',
        'password' => 'new-secret-123',
        'password_confirmation' => 'new-secret-123',
    ])->assertRedirect(route('dashboard'));

    expect($this->user->fresh()->must_change_password)->toBeFalse();
    $this->get(route('dashboard'))->assertOk();
});
