<?php

use App\Models\User;
use App\Security\SecondFactors;
use App\Security\TotpFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('sends a visitor who is not signed in from TOTP setup to sign-in', function (string $method, string $uri) {
    $this->call($method, $uri)->assertRedirect('/login');
})->with([
    'setup screen' => ['GET', '/account/security/totp'],
    'start setup' => ['POST', '/account/security/totp'],
    'confirm' => ['POST', '/account/security/totp/confirm'],
]);

it('starts TOTP setup for the signed-in user and shows the secret and its authenticator link', function () {
    $user = User::factory()->create(['username' => 'frodo']);

    $this->actingAs($user)->post('/account/security/totp')->assertRedirect('/account/security/totp');

    $secret = $user->refresh()->totp_secret;

    expect($secret)->not->toBeNull()
        ->and($user->totp_confirmed_at)->toBeNull();

    $this->get('/account/security/totp')
        ->assertOk()
        ->assertSee($secret)
        ->assertSee('otpauth://totp/', false);
});

it('confirms TOTP for the signed-in user with a valid code', function () {
    $user = User::factory()->create();
    $secret = app(TotpFactor::class)->setUp($user);

    $this->actingAs($user)
        ->post('/account/security/totp/confirm', ['code' => totpCode($secret)])
        ->assertRedirect('/account/security/totp')
        ->assertSessionHasNoErrors();

    expect(app(SecondFactors::class)->hasConfirmed($user->refresh()))->toBeTrue();
});

it('rejects an invalid confirmation code and leaves TOTP unconfirmed', function () {
    $user = User::factory()->create();
    $secret = app(TotpFactor::class)->setUp($user);

    $this->actingAs($user)
        ->from('/account/security/totp')
        ->post('/account/security/totp/confirm', ['code' => totpCode($secret, -10)])
        ->assertRedirect('/account/security/totp')
        ->assertSessionHasErrors('code');

    expect(app(SecondFactors::class)->hasConfirmed($user->refresh()))->toBeFalse();
});

it('resets confirmed TOTP for the signed-in user until a new code is confirmed', function () {
    $user = User::factory()->create();
    $oldSecret = app(TotpFactor::class)->setUp($user);
    app(TotpFactor::class)->confirm($user, totpCode($oldSecret));

    $this->actingAs($user)->post('/account/security/totp')->assertRedirect('/account/security/totp');

    $user->refresh();

    expect($user->totp_secret)->not->toBe($oldSecret)
        ->and(app(SecondFactors::class)->hasConfirmed($user))->toBeFalse();

    $this->get('/account/security/totp')->assertOk()->assertSee($user->totp_secret);
});
