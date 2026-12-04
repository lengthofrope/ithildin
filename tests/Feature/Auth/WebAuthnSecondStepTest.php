<?php

use App\Models\User;
use App\Models\WebAuthnCredential;
use App\Security\LoginThrottle;
use App\Security\PendingSecondStep;
use App\Security\TotpFactor;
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

/**
 * Create a user with confirmed TOTP and a security key, so the second step stays required after the key is
 * removed, pass the password step and return the key.
 */
function pendingWebAuthnSecondStep(): FakeAuthenticator
{
    $user = User::factory()->create(['username' => 'pippin']);
    $secret = app(TotpFactor::class)->setUp($user);
    app(TotpFactor::class)->confirm($user, totpCode($secret));
    $authenticator = new FakeAuthenticator();
    registerSecurityKey($user, $authenticator);

    test()->post('/login', ['username' => 'pippin', 'password' => 'password']);

    return $authenticator;
}

it('rejects an assertion of a removed, foreign or unanswered credential, keeps the user signed out and counts a failure', function (string $case) {
    $authenticator = pendingWebAuthnSecondStep();
    $overrides = [];

    if ($case === 'removed key') {
        WebAuthnCredential::sole()->delete();
    }

    if ($case === 'key of another user') {
        $authenticator = new FakeAuthenticator();
        registerSecurityKey(User::factory()->create(), $authenticator);
    }

    $options = $this->postJson('/login/verify/webauthn/options')->json();

    if ($case === 'reused challenge') {
        $this->postJson('/login/verify/webauthn', ['credential' => (new FakeAuthenticator())->assert($options)]);
    }

    match ($case) {
        'other challenge' => $overrides['challenge'] = 'b3RoZXItY2hhbGxlbmdlLW9mLTMyLWJ5dGVzLWxvbmc',
        'phishing origin' => $overrides['origin'] = 'https://ithildin.example.com',
        default => null,
    };

    $this->postJson('/login/verify/webauthn', ['credential' => $authenticator->assert($options, $overrides)])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('credential');

    $failures = $case === 'reused challenge' ? 2 : 1;
    $this->assertGuest();
    expect(session()->has(PendingSecondStep::SESSION_KEY))->toBeTrue()
        ->and(app(LoginThrottle::class)->usernameFailures('pippin'))->toBe($failures)
        ->and(app(LoginThrottle::class)->ipFailures('127.0.0.1'))->toBe($failures);
})->with(['removed key', 'key of another user', 'reused challenge', 'other challenge', 'phishing origin']);

it('rejects even a valid assertion during a lockout without counting it', function () {
    $authenticator = pendingWebAuthnSecondStep();

    foreach (range(1, 5) as $attempt) {
        $options = $this->postJson('/login/verify/webauthn/options')->json();
        $this->postJson('/login/verify/webauthn', ['credential' => (new FakeAuthenticator())->assert($options)]);
    }

    $options = $this->postJson('/login/verify/webauthn/options')->json();
    $this->postJson('/login/verify/webauthn', ['credential' => $authenticator->assert($options)])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('credential');

    $this->assertGuest();
    expect(app(LoginThrottle::class)->usernameFailures('pippin'))->toBe(5)
        ->and(WebAuthnCredential::sole()->last_used_at)->toBeNull();
});

it('answers a visitor without a pending password step with 401 and no challenge', function (string $uri) {
    $this->postJson($uri, ['credential' => ['id' => 'x']])->assertUnauthorized()->assertJson(['redirect' => route('login')]);

    $this->assertGuest();
    expect(session()->has(WebAuthnFactor::ASSERTION_SESSION_KEY))->toBeFalse();
})->with(['/login/verify/webauthn/options', '/login/verify/webauthn']);

it('rejects malformed credential JSON as a failed attempt instead of failing the request', function (array $credential) {
    pendingWebAuthnSecondStep();
    $this->postJson('/login/verify/webauthn/options');

    $this->postJson('/login/verify/webauthn', ['credential' => $credential])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('credential');

    expect(app(LoginThrottle::class)->usernameFailures('pippin'))->toBe(1);
})->with([
    'missing response' => [['id' => 'abc', 'rawId' => 'abc', 'type' => 'public-key']],
    'response is text' => [['id' => 'abc', 'rawId' => 'abc', 'type' => 'public-key', 'response' => 'garbage']],
    'invalid base64' => [['id' => '***', 'rawId' => '***', 'type' => 'public-key', 'response' => ['clientDataJSON' => '***', 'authenticatorData' => '***', 'signature' => '***']]],
    'attestation instead of assertion' => [['id' => 'abc', 'rawId' => 'abc', 'type' => 'public-key', 'response' => ['clientDataJSON' => 'e30', 'attestationObject' => 'oA']]],
]);
