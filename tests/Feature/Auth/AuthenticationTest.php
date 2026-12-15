<?php

use App\Enums\LoginStatus;
use App\Models\LoginHistory;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Fortify\Features;

beforeEach(function () {
    $this->s = scenario();
});

it('renders the login screen', function () {
    $this->get(route('login'))->assertOk();
});

it('signs in with username and password and records the login', function () {
    $user = $this->s->cashierA;

    $this->post(route('login.store'), ['username' => $user->username, 'password' => 'password'])
        ->assertRedirect(route('dashboard', absolute: false));

    $this->assertAuthenticatedAs($user);
    expect(LoginHistory::withoutGlobalScopes()->where('user_id', $user->id)->value('status'))->toBe(LoginStatus::Success)
        ->and($user->fresh()->last_login_at)->not->toBeNull();
});

it('accepts the username in any letter case', function () {
    $this->post(route('login.store'), ['username' => strtoupper($this->s->cashierA->username), 'password' => 'password']);

    $this->assertAuthenticatedAs($this->s->cashierA);
});

it('rejects a wrong password and records the failure', function () {
    $this->post(route('login.store'), ['username' => $this->s->cashierA->username, 'password' => 'wrong'])
        ->assertSessionHasErrors('username');

    $this->assertGuest();
    expect(LoginHistory::withoutGlobalScopes()->where('user_id', $this->s->cashierA->id)->value('status'))->toBe(LoginStatus::Failed);
});

it('blocks inactive accounts with a neutral message', function () {
    $user = User::factory()->inactive()->forBranch($this->s->a, 'Cashier')->create();

    $this->post(route('login.store'), ['username' => $user->username, 'password' => 'password'])
        ->assertSessionHasErrors(['username' => trans('auth.failed')]);

    $this->assertGuest();
    expect(LoginHistory::withoutGlobalScopes()->where('user_id', $user->id)->value('status'))->toBe(LoginStatus::Inactive);
});

it('blocks accounts without any branch assignment', function () {
    $user = User::factory()->create(['organization_id' => $this->s->organization->id]);
    $user->assignRole('Cashier');

    $this->post(route('login.store'), ['username' => $user->username, 'password' => 'password']);

    $this->assertGuest();
    expect(LoginHistory::withoutGlobalScopes()->where('user_id', $user->id)->value('status'))->toBe(LoginStatus::NoBranch);
});

it('throttles after five failed attempts', function () {
    $username = $this->s->cashierA->username;

    foreach (range(1, 5) as $ignored) {
        $this->post(route('login.store'), ['username' => $username, 'password' => 'wrong']);
    }

    $this->post(route('login.store'), ['username' => $username, 'password' => 'password'])
        ->assertSessionHasErrors('username');
    expect(session('errors')->first('username'))->toStartWith('Too many login attempts');
    $this->assertGuest();
    expect(LoginHistory::withoutGlobalScopes()->where('status', LoginStatus::LockedOut)->exists())->toBeTrue();
    RateLimiter::clear(strtolower($username).'|127.0.0.1');
});

it('redirects two-factor users to the challenge', function () {
    $user = User::factory()->withTwoFactor()->forBranch($this->s->a, 'Cashier')->create();

    $this->post(route('login.store'), ['username' => $user->username, 'password' => 'password'])
        ->assertRedirect(route('two-factor.login'));

    $this->assertGuest();
})->skip(fn () => ! Features::enabled(Features::twoFactorAuthentication()));

it('records sign-outs', function () {
    $this->actingAs($this->s->cashierA)->post(route('logout'))->assertRedirect('/');

    $this->assertGuest();
    expect(LoginHistory::withoutGlobalScopes()->where('status', LoginStatus::Logout)->count())->toBe(1);
});

it('signs out a user who is deactivated during a session', function () {
    $user = $this->s->cashierA;
    $this->actingAs($user)->get(route('dashboard'))->assertOk();

    $user->forceFill(['is_active' => false])->save();

    $this->get(route('dashboard'))->assertRedirect(route('login'));
    $this->assertGuest();
});

it('shows the business name and uploaded logo on the login screen', function () {
    $organization = $this->s->organization;
    $organization->forceFill(['name' => 'Eanda Shop', 'logo_path' => 'logos/eanda.png'])->save();

    $this->get(route('login'))->assertInertia(fn ($page) => $page
        ->where('branding.name', 'Eanda Shop')
        ->where('branding.logo_url', $organization->fresh()->logoUrl())
        ->missing('organization.currency'));
});
