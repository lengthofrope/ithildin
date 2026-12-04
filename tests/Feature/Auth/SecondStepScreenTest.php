<?php

use App\Models\User;
use App\Models\WebAuthnCredential;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Give the user a stored security key under the given name, without running the registration ceremony.
 */
function storedSecurityKey(User $user, string $name): WebAuthnCredential
{
    return WebAuthnCredential::query()->create([
        'user_id' => $user->id,
        'name' => $name,
        'credential_id' => base64_encode($name),
        'credential_source' => '{}',
        'sign_count' => 0,
        'transports' => [],
    ]);
}

it('offers the security key sign-in by name on the second step screen only when the user has keys', function () {
    $user = User::factory()->create(['username' => 'pippin']);
    storedSecurityKey($user, 'YubiKey 5C');
    $this->post('/login', ['username' => 'pippin', 'password' => 'password']);

    $this->get('/login/verify')
        ->assertOk()
        ->assertViewHas('securityKeys', fn ($keys) => $keys->pluck('name')->all() === ['YubiKey 5C'])
        ->assertSee('YubiKey 5C')
        ->assertSee('data-security-key', false);
});

it('lists only the keys of the pending user on the second step screen', function () {
    $other = User::factory()->create(['username' => 'merry']);
    storedSecurityKey($other, 'Merry key');
    userWithTotp('sam');
    $this->post('/login', ['username' => 'sam', 'password' => 'password']);

    $this->get('/login/verify')
        ->assertOk()
        ->assertViewHas('securityKeys', fn ($keys) => $keys->isEmpty())
        ->assertDontSee('Merry key')
        ->assertDontSee('data-security-key', false);
});

it('leads with the security key and hides the TOTP form for a user with keys and no confirmed TOTP', function () {
    $user = User::factory()->create(['username' => 'frodo']);
    storedSecurityKey($user, 'YubiKey 5C');
    $this->post('/login', ['username' => 'frodo', 'password' => 'password']);

    $this->get('/login/verify')
        ->assertOk()
        ->assertViewHas('totpConfirmed', false)
        ->assertDontSee('name="code"', false)
        ->assertDontSee(route('login.verify.totp'), false)
        ->assertSee('data-security-key', false)
        ->assertSee('id="trust-device"', false)
        ->assertSee('name="recovery_code"', false);
});

it('keeps the TOTP form first and offers no security key for a user with TOTP only', function () {
    userWithTotp('sam');
    $this->post('/login', ['username' => 'sam', 'password' => 'password']);

    $this->get('/login/verify')
        ->assertOk()
        ->assertViewHas('totpConfirmed', true)
        ->assertSee('name="code"', false)
        ->assertSee(route('login.verify.totp'), false)
        ->assertDontSee('data-security-key', false)
        ->assertSee('name="recovery_code"', false);
});

it('keeps the TOTP form first and lists the security key among other ways for a user with both', function () {
    userWithTotp('rosie');
    storedSecurityKey(User::query()->where('username', 'rosie')->firstOrFail(), 'Rosie key');
    $this->post('/login', ['username' => 'rosie', 'password' => 'password']);

    $this->get('/login/verify')
        ->assertOk()
        ->assertViewHas('totpConfirmed', true)
        ->assertSee('name="code"', false)
        ->assertSee('data-security-key', false)
        ->assertSee('name="recovery_code"', false);
});
