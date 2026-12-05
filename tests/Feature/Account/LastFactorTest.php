<?php

use App\Models\RealmMembership;
use App\Models\User;
use App\Realms\RealmRole;
use App\Models\WebAuthnCredential;
use App\Security\TotpFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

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

it('refuses to reset TOTP when it is the only confirmed factor of a global admin', function () {
    $admin = User::factory()->globalAdmin()->create();
    $secret = app(TotpFactor::class)->setUp($admin);
    app(TotpFactor::class)->confirm($admin, totpCode($secret));

    $this->actingAs($admin)
        ->from('/account/security/totp')
        ->post('/account/security/totp')
        ->assertRedirect('/account/security/totp')
        ->assertSessionHasErrors('totp');

    $admin->refresh();

    expect($admin->totp_secret)->toBe($secret)
        ->and($admin->totp_confirmed_at)->not->toBeNull();
});

it('resets TOTP of a global admin who also has a security key', function () {
    $admin = User::factory()->globalAdmin()->create();
    $secret = app(TotpFactor::class)->setUp($admin);
    app(TotpFactor::class)->confirm($admin, totpCode($secret));
    $this->actingAs($admin);
    registeredCredential($admin);

    $this->post('/account/security/totp')->assertSessionHasNoErrors();

    expect($admin->refresh()->totp_secret)->not->toBe($secret)
        ->and($admin->totp_confirmed_at)->toBeNull();
});

it('leaves the user model on the stored TOTP after a refused reset', function () {
    $admin = User::factory()->globalAdmin()->create();
    $secret = app(TotpFactor::class)->setUp($admin);
    app(TotpFactor::class)->confirm($admin, totpCode($secret));

    expect(fn () => app(TotpFactor::class)->setUp($admin))->toThrow(ValidationException::class)
        ->and($admin->totp_secret)->toBe($secret)
        ->and($admin->totp_confirmed_at)->not->toBeNull();
});

it('refuses to remove the only security key of a realm admin', function () {
    $user = User::factory()->create();
    RealmMembership::factory()->create(['user_id' => $user->id, 'role' => RealmRole::RealmAdmin]);
    $this->actingAs($user);
    $key = registeredCredential($user);

    $this->deleteJson("/account/security/webauthn/{$key->id}")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('credential');

    expect(WebAuthnCredential::query()->whereKey($key->id)->exists())->toBeTrue();
});

it('refuses to reset TOTP when it is the only confirmed factor of a realm admin', function () {
    $user = User::factory()->create();
    RealmMembership::factory()->create(['user_id' => $user->id, 'role' => RealmRole::RealmAdmin]);
    $secret = app(TotpFactor::class)->setUp($user);
    app(TotpFactor::class)->confirm($user, totpCode($secret));

    $this->actingAs($user)
        ->from('/account/security/totp')
        ->post('/account/security/totp')
        ->assertSessionHasErrors('totp');

    expect($user->refresh()->totp_secret)->toBe($secret);
});

it('removes the only security key of a contributor', function () {
    $user = User::factory()->create();
    RealmMembership::factory()->create(['user_id' => $user->id, 'role' => RealmRole::Contributor]);
    $this->actingAs($user);
    $key = registeredCredential($user);

    $this->deleteJson("/account/security/webauthn/{$key->id}")->assertNoContent();

    expect(WebAuthnCredential::query()->whereKey($key->id)->exists())->toBeFalse();
});
