<?php

use App\Models\TrustedDevice;
use App\Models\User;
use App\Security\PendingSecondStep;
use App\Security\TotpFactor;
use App\Security\TrustedDevices;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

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

it('sets a trusted-device cookie whose hashed token is stored for 30 days when the device is trusted', function () {
    $this->freezeSecond();
    $secret = userWithTotp('sam');
    $this->post('/login', ['username' => 'sam', 'password' => 'password']);

    $response = $this->post('/login/verify/totp', ['code' => totpCode($secret), 'trust_device' => '1'])
        ->assertRedirect('/')
        ->assertCookie(TrustedDevices::COOKIE);

    $cookie = $response->getCookie(TrustedDevices::COOKIE, decrypt: false);
    $token = $response->getCookie(TrustedDevices::COOKIE)->getValue();
    $device = TrustedDevice::sole();

    expect($device->user_id)->toBe(User::firstWhere('username', 'sam')->id)
        ->and($device->token_hash)->toBe(hash('sha256', $token))
        ->and($device->expires_at->equalTo(now()->addDays(30)))->toBeTrue()
        ->and($cookie->getExpiresTime())->toBe(now()->addDays(30)->getTimestamp())
        ->and($cookie->isHttpOnly())->toBeTrue();
});

it('sets no trusted-device cookie and stores no token when the device is not trusted', function () {
    $secret = userWithTotp('sam');
    $this->post('/login', ['username' => 'sam', 'password' => 'password']);

    $this->post('/login/verify/totp', ['code' => totpCode($secret)])
        ->assertRedirect('/')
        ->assertCookieMissing(TrustedDevices::COOKIE);

    expect(TrustedDevice::count())->toBe(0);
});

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

it('skips the second step on the next sign-in with a valid trusted-device cookie', function () {
    $token = trustedDeviceToken('sam', userWithTotp('sam'));
    $sessionId = session()->getId();

    $this->withCookie(TrustedDevices::COOKIE, $token)
        ->post('/login', ['username' => 'sam', 'password' => 'password'])
        ->assertRedirect('/');

    $this->assertAuthenticatedAs(User::firstWhere('username', 'sam'));
    expect(session()->has(PendingSecondStep::SESSION_KEY))->toBeFalse()
        ->and(session()->getId())->not->toBe($sessionId);
});

it('asks for the second step on a sign-in without a trusted-device cookie or with an unknown token', function (?string $token) {
    trustedDeviceToken('sam', userWithTotp('sam'));

    $request = $token === null ? $this : $this->withCookie(TrustedDevices::COOKIE, $token);
    $request->post('/login', ['username' => 'sam', 'password' => 'password'])->assertRedirect('/login/verify');

    $this->assertGuest();
})->with(['no cookie' => null, 'unknown token' => 'not-a-trusted-device-token']);

it('asks for the second step when the trusted-device cookie belongs to another user', function () {
    $token = trustedDeviceToken('sam', userWithTotp('sam'));
    userWithTotp('rosie');

    $this->withCookie(TrustedDevices::COOKIE, $token)
        ->post('/login', ['username' => 'rosie', 'password' => 'password'])
        ->assertRedirect('/login/verify');

    $this->assertGuest();
});

it('asks for the second step once the trusted-device token has expired', function () {
    $token = trustedDeviceToken('sam', userWithTotp('sam'));

    $this->travel(TrustedDevices::LIFETIME_DAYS)->days();
    $this->travel(1)->seconds();

    $this->withCookie(TrustedDevices::COOKIE, $token)
        ->post('/login', ['username' => 'sam', 'password' => 'password'])
        ->assertRedirect('/login/verify');

    $this->assertGuest();
});
