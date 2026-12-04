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
