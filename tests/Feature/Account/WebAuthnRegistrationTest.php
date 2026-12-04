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
