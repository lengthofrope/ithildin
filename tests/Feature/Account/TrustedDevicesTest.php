<?php

use App\Models\User;
use App\Security\RecoveryCodes;
use App\Security\TrustedDevices;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Pass both steps for the user with a recovery code, trusting the device, sign out and return the token of the
 * trusted-device cookie; a second device can then be trusted within the same TOTP time step.
 */
function trustedDeviceTokenByRecoveryCode(string $username): string
{
    $code = app(RecoveryCodes::class)->generate(User::firstWhere('username', $username))[0];
    test()->post('/login', ['username' => $username, 'password' => 'password']);
    $token = test()->post('/login/verify/recovery-code', ['recovery_code' => $code, 'trust_device' => '1'])
        ->getCookie(TrustedDevices::COOKIE)
        ->getValue();
    test()->post('/logout');

    return $token;
}

it('asks for the second step again on every trusted device once the user revokes them', function () {
    $tokens = [trustedDeviceToken('sam', userWithTotp('sam')), trustedDeviceTokenByRecoveryCode('sam')];

    $this->actingAs(User::firstWhere('username', 'sam'))
        ->from('/account/security/totp')
        ->delete('/account/security/trusted-devices')
        ->assertRedirect('/account/security/totp')
        ->assertSessionHas('status', 'trusted-devices-revoked');
    $this->post('/logout');

    foreach ($tokens as $token) {
        $this->withCookie(TrustedDevices::COOKIE, $token)
            ->post('/login', ['username' => 'sam', 'password' => 'password'])
            ->assertRedirect('/login/verify');
        $this->assertGuest();
        $this->post('/logout');
    }
});

it('keeps the trusted devices of other users when a user revokes their own', function () {
    userWithTotp('sam');
    $token = trustedDeviceToken('rosie', userWithTotp('rosie'));

    $this->actingAs(User::firstWhere('username', 'sam'))->delete('/account/security/trusted-devices');
    $this->post('/logout');

    $this->withCookie(TrustedDevices::COOKIE, $token)
        ->post('/login', ['username' => 'rosie', 'password' => 'password'])
        ->assertRedirect('/');
    $this->assertAuthenticatedAs(User::firstWhere('username', 'rosie'));
});

it('sends a guest away from revoking trusted devices without revoking any', function () {
    trustedDeviceToken('sam', userWithTotp('sam'));

    $this->delete('/account/security/trusted-devices')->assertRedirect('/login');

    $this->assertDatabaseCount('trusted_devices', 1);
});
