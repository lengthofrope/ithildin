<?php

use App\Models\User;
use App\Models\WebAuthnCredential;
use App\Security\LoginThrottle;
use App\Security\PendingSecondStep;
use App\Security\SecondFactors;
use App\Security\TotpFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAuthenticator;

uses(RefreshDatabase::class);

/**
 * Create a global admin without a confirmed factor and pass the password step, which forces factor setup.
 */
function adminInForcedSetup(): User
{
    $admin = User::factory()->globalAdmin()->create(['username' => 'galadriel']);

    test()->post('/login', ['username' => 'galadriel', 'password' => 'password']);

    return $admin;
}

it('registers a security key in forced setup and signs the global admin in with a fresh session', function () {
    $admin = adminInForcedSetup();
    $authenticator = new FakeAuthenticator();
    $sessionId = session()->getId();

    $options = $this->postJson('/login/setup/webauthn/options')->assertOk()->json();

    $this->postJson('/login/setup/webauthn', ['name' => 'Desk key', 'credential' => $authenticator->attest($options)])
        ->assertOk()
        ->assertJson(['redirect' => url('/')]);

    $this->assertAuthenticatedAs($admin);
    expect(WebAuthnCredential::sole()->name)->toBe('Desk key')
        ->and(WebAuthnCredential::sole()->user_id)->toBe($admin->id)
        ->and(app(SecondFactors::class)->hasConfirmed($admin->refresh()))->toBeTrue()
        ->and(session()->has(PendingSecondStep::SESSION_KEY))->toBeFalse()
        ->and(session()->getId())->not->toBe($sessionId);
});

it('keeps the global admin signed out and without a key when the credential does not answer the challenge', function () {
    adminInForcedSetup();
    $authenticator = new FakeAuthenticator();
    $options = $this->postJson('/login/setup/webauthn/options')->json();

    $this->postJson('/login/setup/webauthn', [
        'name' => 'Desk key',
        'credential' => $authenticator->attest($options, ['challenge' => 'AAAA']),
    ])->assertStatus(422)->assertJsonValidationErrors('credential');

    $this->assertGuest();
    expect(WebAuthnCredential::count())->toBe(0);
});

it('answers 401 with a redirect to sign-in on both endpoints without a pending password step', function (string $uri) {
    $this->postJson($uri, ['name' => 'Desk key', 'credential' => ['id' => 'x']])
        ->assertStatus(401)
        ->assertJson(['redirect' => route('login')]);

    $this->assertGuest();
})->with(['/login/setup/webauthn/options', '/login/setup/webauthn']);

it('sends a user pending the second step, not forced setup, away from both endpoints', function (string $uri) {
    $user = User::factory()->create(['username' => 'samwise']);
    $secret = app(TotpFactor::class)->setUp($user);
    app(TotpFactor::class)->confirm($user, totpCode($secret));
    $this->post('/login', ['username' => 'samwise', 'password' => 'password']);

    $this->postJson($uri, ['name' => 'Rogue key', 'credential' => ['id' => 'x']])
        ->assertRedirect('/login/verify');

    $this->assertGuest();
    expect(WebAuthnCredential::count())->toBe(0);
})->with(['/login/setup/webauthn/options', '/login/setup/webauthn']);

it('refuses both endpoints once the global admin already has a confirmed factor', function (string $uri) {
    $admin = User::factory()->globalAdmin()->create(['username' => 'galadriel']);
    $secret = app(TotpFactor::class)->setUp($admin);
    app(TotpFactor::class)->confirm($admin, totpCode($secret));
    $this->post('/login', ['username' => 'galadriel', 'password' => 'password']);

    $this->postJson($uri, ['name' => 'Rogue key', 'credential' => ['id' => 'x']])
        ->assertRedirect('/login/verify');

    $this->assertGuest();
    expect(WebAuthnCredential::count())->toBe(0);
})->with(['/login/setup/webauthn/options', '/login/setup/webauthn']);

it('still blocks other routes for an admin in forced setup', function () {
    adminInForcedSetup();

    $this->get('/')->assertRedirect('/login/setup');
    $this->postJson('/login/verify/webauthn/options')->assertRedirect('/login/setup');
});
