<?php

use App\Models\User;
use App\Security\PendingSecondStep;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Create a user whose TOTP factor is confirmed.
 */
function userWithConfirmedTotp(): User
{
    return User::factory()->create([
        'username' => 'frodo',
        'totp_secret' => 'JBSWY3DPEHPK3PXP',
        'totp_confirmed_at' => now(),
    ]);
}

it('leaves a user with a confirmed factor signed out and sends them to the second step', function () {
    $user = userWithConfirmedTotp();

    $this->post('/login', ['username' => 'frodo', 'password' => 'password'])
        ->assertRedirect('/login/verify')
        ->assertSessionHas(PendingSecondStep::SESSION_KEY.'.user_id', $user->id);

    $this->assertGuest();
});

it('sends a visitor without a pending second step from the second step back to sign-in', function () {
    $this->get('/login/verify')->assertRedirect('/login');
});

it('keeps the pending second step for 10 minutes and then sends the user back to sign-in', function () {
    userWithConfirmedTotp();
    $this->post('/login', ['username' => 'frodo', 'password' => 'password']);

    $this->travel(10)->minutes();
    $this->get('/login/verify')->assertOk();

    $this->travel(1)->seconds();
    $this->get('/login/verify')->assertRedirect('/login');
    $this->assertGuest();
});

it('does not count an unconfirmed TOTP secret as a factor', function () {
    $user = User::factory()->create([
        'username' => 'frodo',
        'totp_secret' => 'JBSWY3DPEHPK3PXP',
        'totp_confirmed_at' => null,
    ]);

    $this->post('/login', ['username' => 'frodo', 'password' => 'password'])
        ->assertRedirect('/account/security')
        ->assertSessionMissing(PendingSecondStep::SESSION_KEY);

    $this->assertAuthenticatedAs($user);
});

it('sends a user pending the second step from app pages to the second step', function (string $uri) {
    userWithConfirmedTotp();
    $this->post('/login', ['username' => 'frodo', 'password' => 'password']);

    $this->get($uri)->assertRedirect('/login/verify');
    $this->assertGuest();
})->with([
    'home' => '/',
    'factor setup' => '/login/setup',
]);

it('lets a user pending the second step back to the sign-in form', function () {
    userWithConfirmedTotp();
    $this->post('/login', ['username' => 'frodo', 'password' => 'password']);

    $this->get('/login')->assertOk();
});

it('stops redirecting app pages to the second step once it has expired', function () {
    userWithConfirmedTotp();
    $this->post('/login', ['username' => 'frodo', 'password' => 'password']);

    $this->travel(10)->minutes();
    $this->travel(1)->seconds();

    $this->get('/')->assertRedirect('/login');
});

it('treats a malformed pending entry as no pending second step and drops it', function () {
    $this->withSession([PendingSecondStep::SESSION_KEY => ['user_id' => 1]]);

    $this->get('/')->assertRedirect('/login');

    expect(session()->has(PendingSecondStep::SESSION_KEY))->toBeFalse();
});
