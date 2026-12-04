<?php

use App\Models\User;
use App\Models\WebAuthnCredential;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\FakeAuthenticator;
use Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature');

/**
 * Return the code an authenticator app shows for the secret, the given number of time steps from now.
 */
function totpCode(string $secret, int $stepsFromNow = 0): string
{
    $google2fa = new Google2FA();

    return $google2fa->oathTotp($secret, $google2fa->getTimestamp() + $stepsFromNow);
}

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
