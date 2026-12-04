<?php

use App\Models\User;
use App\Models\WebAuthnCredential;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('refuses to remove the only security key of a global admin', function () {
    $admin = User::factory()->globalAdmin()->create();
    $this->actingAs($admin);
    $key = registeredCredential($admin);

    $this->deleteJson("/account/security/webauthn/{$key->id}")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('credential');

    expect(WebAuthnCredential::query()->whereKey($key->id)->exists())->toBeTrue();
});

it('removes a security key when another confirmed factor remains or the user is no global admin', function (string $case) {
    $user = User::factory()->create(['is_global_admin' => $case !== 'user with only this key']);
    $this->actingAs($user);
    $key = registeredCredential($user);

    match ($case) {
        'admin with a second key' => registeredCredential($user),
        'admin with confirmed TOTP' => $user->forceFill(['totp_secret' => 'JBSWY3DPEHPK3PXP', 'totp_confirmed_at' => now()])->save(),
        'user with only this key' => null,
    };

    $this->deleteJson("/account/security/webauthn/{$key->id}")->assertNoContent();

    expect(WebAuthnCredential::query()->whereKey($key->id)->exists())->toBeFalse();
})->with(['admin with a second key', 'admin with confirmed TOTP', 'user with only this key']);
