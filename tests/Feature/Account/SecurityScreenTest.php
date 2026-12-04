<?php

use App\Models\User;
use App\Models\WebAuthnCredential;
use App\Security\RecoveryCodes;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Store a security key with the given name for the user without running a ceremony.
 */
function namedSecurityKey(User $user, string $name): WebAuthnCredential
{
    return WebAuthnCredential::create([
        'user_id' => $user->id,
        'name' => $name,
        'credential_id' => 'cred-'.$name.'-'.$user->id,
        'credential_source' => '{}',
        'transports' => [],
    ]);
}

it('sends a guest to the sign-in screen instead of Account › Security', function () {
    $this->get('/account/security')->assertRedirect('/login');
});

it('lists the security keys of the signed-in user by name and none of another user', function () {
    $user = User::factory()->create();
    $key = namedSecurityKey($user, 'YubiKey 5C');
    namedSecurityKey(User::factory()->create(), 'Strangers key');

    $this->actingAs($user)->get('/account/security')
        ->assertOk()
        ->assertSeeText('YubiKey 5C')
        ->assertDontSeeText('Strangers key')
        ->assertSee('data-remove-url="'.route('account.webauthn.destroy', $key->id).'"', false);
});

it('offers to register a security key and shows the empty state without any', function () {
    $this->actingAs(User::factory()->create())->get('/account/security')
        ->assertOk()
        ->assertSeeText('No security keys registered.')
        ->assertSee('data-options-url="'.route('account.webauthn.options').'"', false)
        ->assertSee('data-register-url="'.route('account.webauthn.store').'"', false);
});

it('shows whether TOTP is set up and links to its setup', function () {
    $without = User::factory()->create();
    $this->actingAs($without)->get('/account/security')
        ->assertSeeText('Not set up')
        ->assertSee(route('account.totp.show'), false);

    userWithTotp('sam');
    $this->actingAs(User::firstWhere('username', 'sam'))->get('/account/security')
        ->assertDontSeeText('Not set up')
        ->assertSeeText('Set up');
});

it('shows how many recovery codes are left and links to regenerating them', function () {
    $user = User::factory()->create();
    app(RecoveryCodes::class)->generate($user);

    $this->actingAs($user)->get('/account/security')
        ->assertSeeText('10 recovery codes left')
        ->assertSee(route('account.recovery-codes.show'), false);
});

it('offers to revoke trusted devices and reports that they were revoked', function () {
    $this->actingAs(User::factory()->create())
        ->withSession(['status' => 'trusted-devices-revoked'])
        ->get('/account/security')
        ->assertSee('action="'.route('account.trusted-devices.destroy').'"', false)
        ->assertSee('name="_method" value="DELETE"', false)
        ->assertSeeText('Trusted devices were revoked.');
});

it('renders without inline styles, event handlers or scripts and carries the CSRF token for the script', function () {
    $user = User::factory()->create();
    namedSecurityKey($user, 'Key');

    $html = $this->actingAs($user)->get('/account/security')->getContent();

    expect($html)->not->toMatch('/\sstyle\s*=/i')
        ->and($html)->not->toMatch('/\son[a-z]+\s*=/i')
        ->and($html)->not->toMatch('/<script(?![^>]*\ssrc=)/i')
        ->and($html)->toContain('name="csrf-token"');
});

it('shows the recovery codes page and the TOTP page inside the app shell', function (string $uri) {
    $this->actingAs(User::factory()->create())->get($uri)->assertOk()->assertSee('shell__nav', false);
})->with(['/account/security/recovery-codes', '/account/security/totp']);
