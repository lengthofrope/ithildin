<?php

use App\Models\User;
use App\Security\PendingSecondStep;
use App\Security\SecondFactors;
use App\Security\TotpFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Create a global admin without a confirmed factor and pass the password step, which forces factor setup.
 */
function adminPendingFactorSetup(): User
{
    $admin = User::factory()->globalAdmin()->create(['username' => 'galadriel']);

    test()->post('/login', ['username' => 'galadriel', 'password' => 'password']);

    return $admin;
}

it('starts TOTP setup for a global admin in forced setup and shows the secret on the setup screen', function () {
    $admin = adminPendingFactorSetup();

    $this->post('/login/setup/totp')->assertRedirect('/login/setup');

    $secret = $admin->refresh()->totp_secret;

    expect($secret)->not->toBeNull()
        ->and($admin->totp_confirmed_at)->toBeNull();

    $this->get('/login/setup')
        ->assertOk()
        ->assertSee($secret)
        ->assertSee('otpauth://totp/', false);
    $this->assertGuest();
});

it('signs the global admin in once forced setup confirms TOTP with a valid code', function () {
    $admin = adminPendingFactorSetup();
    $this->post('/login/setup/totp');
    $sessionId = session()->getId();

    $this->post('/login/setup/totp/confirm', ['code' => totpCode($admin->refresh()->totp_secret)])
        ->assertRedirect('/');

    $this->assertAuthenticatedAs($admin);
    expect(app(SecondFactors::class)->hasConfirmed($admin->refresh()))->toBeTrue()
        ->and(session()->has(PendingSecondStep::SESSION_KEY))->toBeFalse()
        ->and(session()->getId())->not->toBe($sessionId);
});

it('keeps the global admin in forced setup and signed out after an invalid code', function () {
    $admin = adminPendingFactorSetup();
    $this->post('/login/setup/totp');

    $this->from('/login/setup')
        ->post('/login/setup/totp/confirm', ['code' => totpCode($admin->refresh()->totp_secret, -10)])
        ->assertRedirect('/login/setup')
        ->assertSessionHasErrors('code');

    $this->assertGuest();
    expect(app(SecondFactors::class)->hasConfirmed($admin->refresh()))->toBeFalse();
    $this->get('/')->assertRedirect('/login/setup');
});

it('sends a visitor without a pending password step from forced TOTP setup back to sign-in', function (string $uri) {
    $this->post($uri, ['code' => '123456'])->assertRedirect('/login');

    $this->assertGuest();
})->with(['/login/setup/totp', '/login/setup/totp/confirm']);

it('does not let a user pending the second step reset TOTP through forced setup to skip that step', function (string $uri) {
    $user = User::factory()->create(['username' => 'samwise']);
    $secret = app(TotpFactor::class)->setUp($user);
    app(TotpFactor::class)->confirm($user, totpCode($secret));
    $this->post('/login', ['username' => 'samwise', 'password' => 'password']);

    $this->post($uri, ['code' => totpCode($secret, 1)])->assertRedirect('/login/verify');

    $this->assertGuest();
    expect($user->refresh()->totp_secret)->toBe($secret)
        ->and(app(SecondFactors::class)->hasConfirmed($user))->toBeTrue();
})->with(['/login/setup/totp', '/login/setup/totp/confirm']);

it('shows the unconfirmed secret as an inline QR code SVG without inline styles on the setup screen', function () {
    adminPendingFactorSetup();
    $this->post('/login/setup/totp');

    $page = $this->get('/login/setup')->assertOk()->getContent();

    expect($page)->toContain('<svg')
        ->and($page)->toContain('class="qr"')
        ->and($page)->not->toContain('style=')
        ->and($page)->not->toContain('<?xml');
});

it('offers the security key next to TOTP on the setup screen with the endpoints for the browser', function () {
    adminPendingFactorSetup();

    $this->get('/login/setup')
        ->assertOk()
        ->assertSee('data-security-key-setup', false)
        ->assertSee(route('login.setup.webauthn.options'), false)
        ->assertSee(route('login.setup.webauthn'), false)
        ->assertSee(route('login.setup.totp'), false);
});
