<?php

use App\Models\User;
use App\Models\WebAuthnCredential;
use App\Security\PendingSecondStep;
use App\Security\WebAuthnFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAuthenticator;

uses(RefreshDatabase::class);

/**
 * Register a security key for the user through the registration ceremony, as Account › Security does.
 */
function registerSecurityKey(User $user, FakeAuthenticator $authenticator, string $name = 'YubiKey'): void
{
    $factor = app(WebAuthnFactor::class);
    $factor->register($user, $name, $authenticator->attest($factor->registrationOptions($user)));
}

it('asks a user whose only factor is a security key for the second step after the password step', function () {
    $user = User::factory()->create(['username' => 'pippin']);
    registerSecurityKey($user, new FakeAuthenticator());

    $this->post('/login', ['username' => 'pippin', 'password' => 'password'])->assertRedirect('/login/verify');

    $this->assertGuest();
});

it('completes the sign-in with an assertion of a registered security key in a fresh session', function () {
    $user = User::factory()->create(['username' => 'pippin']);
    $authenticator = new FakeAuthenticator();
    registerSecurityKey($user, $authenticator);
    $this->post('/login', ['username' => 'pippin', 'password' => 'password']);
    $sessionId = session()->getId();

    $options = $this->postJson('/login/verify/webauthn/options')->assertOk()->json();

    expect(array_column($options['allowCredentials'], 'id'))->toBe([$authenticator->encodedCredentialId()]);

    $this->postJson('/login/verify/webauthn', ['credential' => $authenticator->assert($options)])
        ->assertOk()
        ->assertJson(['redirect' => url('/')]);

    $this->assertAuthenticatedAs($user);
    expect(session()->has(PendingSecondStep::SESSION_KEY))->toBeFalse()
        ->and(session()->getId())->not->toBe($sessionId)
        ->and(WebAuthnCredential::sole()->sign_count)->toBe(2)
        ->and(WebAuthnCredential::sole()->last_used_at)->not->toBeNull();
});
