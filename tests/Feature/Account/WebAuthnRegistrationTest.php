<?php

use App\Models\User;
use App\Models\WebAuthnCredential;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAuthenticator;

uses(RefreshDatabase::class);

it('stores a named security key for the signed-in user after a valid registration', function () {
    $user = User::factory()->create(['username' => 'samwise']);
    $authenticator = new FakeAuthenticator();

    $options = $this->actingAs($user)->postJson('/account/security/webauthn/options')->assertOk()->json();

    $this->postJson('/account/security/webauthn', [
        'name' => 'YubiKey 5C',
        'credential' => $authenticator->attest($options),
    ])->assertCreated();

    $credential = WebAuthnCredential::sole();
    expect($credential->user_id)->toBe($user->id)
        ->and($credential->name)->toBe('YubiKey 5C')
        ->and($credential->credential_id)->toBe($authenticator->encodedCredentialId());
});

it('rejects a registration that answers a used, missing or expired challenge, or comes from another origin', function (string $case) {
    $user = User::factory()->create();
    $authenticator = new FakeAuthenticator();
    $options = $this->actingAs($user)->postJson('/account/security/webauthn/options')->json();
    $overrides = [];

    match ($case) {
        'reused challenge' => $this->postJson('/account/security/webauthn', [
            'name' => 'First',
            'credential' => (new FakeAuthenticator())->attest($options),
        ])->assertCreated(),
        'no challenge in session' => session()->forget('webauthn.registration'),
        'expired challenge' => $this->travel(config('webauthn.timeout_seconds') + 1)->seconds(),
        'other challenge' => $overrides['challenge'] = 'b3RoZXItY2hhbGxlbmdlLW9mLTMyLWJ5dGVzLWxvbmc',
        'phishing origin' => $overrides['origin'] = 'https://ithildin.example.com',
    };

    $this->postJson('/account/security/webauthn', [
        'name' => 'YubiKey',
        'credential' => $authenticator->attest($options, $overrides),
    ])->assertUnprocessable()->assertJsonValidationErrors('credential');

    expect(WebAuthnCredential::query()->where('credential_id', $authenticator->encodedCredentialId())->exists())->toBeFalse();
})->with(['reused challenge', 'no challenge in session', 'expired challenge', 'other challenge', 'phishing origin']);

it('rejects a registration that answers the challenge of another user in the same session', function () {
    $victim = User::factory()->create();
    $options = $this->actingAs(User::factory()->create())->postJson('/account/security/webauthn/options')->json();

    $this->actingAs($victim)->postJson('/account/security/webauthn', [
        'name' => 'YubiKey',
        'credential' => (new FakeAuthenticator())->attest($options),
    ])->assertUnprocessable();

    expect(WebAuthnCredential::query()->count())->toBe(0);
});

it('sends a guest away from security key registration', function (string $uri) {
    $this->post($uri)->assertRedirect('/login');
})->with(['/account/security/webauthn/options', '/account/security/webauthn']);

it('removes a security key of the signed-in user but not one of another user', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $this->actingAs($other);
    $foreign = registeredCredential($other);
    $this->actingAs($user);
    $own = registeredCredential($user);

    $this->deleteJson("/account/security/webauthn/{$foreign->id}")->assertNotFound();
    $this->deleteJson("/account/security/webauthn/{$own->id}")->assertNoContent();

    expect(WebAuthnCredential::query()->pluck('id')->all())->toBe([$foreign->id]);
});

/**
 * Register a security key for the signed-in user through the endpoints and return the stored credential.
 */
function registeredCredential(User $user): WebAuthnCredential
{
    $options = test()->postJson('/account/security/webauthn/options')->json();
    $id = test()->postJson('/account/security/webauthn', [
        'name' => 'Key of '.$user->username,
        'credential' => (new FakeAuthenticator())->attest($options),
    ])->assertCreated()->json('id');

    return WebAuthnCredential::query()->findOrFail($id);
}

it('rejects malformed credential JSON at registration instead of failing the request', function (array $credential) {
    $this->actingAs(User::factory()->create())->postJson('/account/security/webauthn/options');

    $this->postJson('/account/security/webauthn', ['name' => 'YubiKey', 'credential' => $credential])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('credential');
})->with([
    'missing response' => [['id' => 'abc', 'rawId' => 'abc', 'type' => 'public-key']],
    'response is text' => [['id' => 'abc', 'rawId' => 'abc', 'type' => 'public-key', 'response' => 'garbage']],
    'assertion instead of attestation' => [['id' => 'abc', 'rawId' => 'abc', 'type' => 'public-key', 'response' => ['clientDataJSON' => 'e30', 'authenticatorData' => 'AA', 'signature' => 'AA']]],
]);
