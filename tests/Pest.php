<?php

use App\Models\User;
use App\Models\WebAuthnCredential;
use App\Security\TotpFactor;
use App\Security\TrustedDevices;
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

/**
 * Create a user with confirmed TOTP and return the TOTP secret.
 */
function userWithTotp(string $username): string
{
    $user = User::factory()->create(['username' => $username]);
    $secret = app(TotpFactor::class)->setUp($user);
    app(TotpFactor::class)->confirm($user, totpCode($secret, -1));

    return $secret;
}

/**
 * Pass both steps for the user, trusting the device, sign out and return the token of the trusted-device cookie.
 */
function trustedDeviceToken(string $username, string $secret): string
{
    test()->post('/login', ['username' => $username, 'password' => 'password']);
    $token = test()->post('/login/verify/totp', ['code' => totpCode($secret), 'trust_device' => '1'])
        ->getCookie(TrustedDevices::COOKIE)
        ->getValue();
    test()->post('/logout');

    return $token;
}
