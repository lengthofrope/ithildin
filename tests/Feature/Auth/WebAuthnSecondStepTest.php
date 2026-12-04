<?php

use App\Models\User;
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
