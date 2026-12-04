<?php

use App\Models\User;
use App\Security\LoginThrottle;
use App\Security\PendingSecondStep;
use App\Security\TotpFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Create a user with confirmed TOTP, pass the password step and return the TOTP secret.
 */
function pendingTotpSecondStep(): string
{
    $user = User::factory()->create(['username' => 'pippin']);
    $secret = app(TotpFactor::class)->setUp($user);
    app(TotpFactor::class)->confirm($user, totpCode($secret, -1));

    test()->post('/login', ['username' => 'pippin', 'password' => 'password']);

    return $secret;
}

it('completes the sign-in with a valid TOTP code in a fresh session without the pending step', function () {
    $secret = pendingTotpSecondStep();
    $sessionId = session()->getId();

    $this->post('/login/verify/totp', ['code' => totpCode($secret)])->assertRedirect('/');

    $this->assertAuthenticatedAs(User::firstWhere('username', 'pippin'));
    expect(session()->has(PendingSecondStep::SESSION_KEY))->toBeFalse()
        ->and(session()->getId())->not->toBe($sessionId);
});

it('returns to the page that sent the visitor to sign-in after a valid TOTP code', function () {
    $secret = pendingTotpSecondStep();
    session()->put('url.intended', url('/account/security/totp'));

    $this->post('/login/verify/totp', ['code' => totpCode($secret)])->assertRedirect('/account/security/totp');
});

it('rejects an invalid, reused or older TOTP code and keeps the user signed out in the second step', function (string $kind) {
    $secret = pendingTotpSecondStep();

    if ($kind !== 'invalid') {
        $this->post('/login/verify/totp', ['code' => totpCode($secret, $kind === 'reused' ? 0 : 1)]);
        $this->post('/logout');
        $this->post('/login', ['username' => 'pippin', 'password' => 'password']);
    }

    $code = match ($kind) {
        'invalid' => totpCode($secret, -10),
        'reused' => totpCode($secret),
        'older' => totpCode($secret),
    };

    $this->from('/login/verify')
        ->post('/login/verify/totp', ['code' => $code])
        ->assertRedirect('/login/verify')
        ->assertSessionHasErrors('code');

    $this->assertGuest();
    $this->get('/login/verify')->assertOk();
})->with(['invalid', 'reused', 'older']);

it('requires a code', function () {
    pendingTotpSecondStep();

    $this->post('/login/verify/totp', ['code' => ''])->assertSessionHasErrors('code');

    $this->assertGuest();
});

it('sends a visitor without a pending password step from TOTP verification back to sign-in', function () {
    $this->post('/login/verify/totp', ['code' => '123456'])->assertRedirect('/login');

    $this->assertGuest();
});

it('keeps a global admin in forced setup away from TOTP verification', function () {
    User::factory()->globalAdmin()->create(['username' => 'galadriel']);
    $this->post('/login', ['username' => 'galadriel', 'password' => 'password']);

    $this->post('/login/verify/totp', ['code' => '123456'])->assertRedirect('/login/setup');

    $this->assertGuest();
});

it('counts an invalid or reused TOTP code as a failed attempt for the username and the IP', function (string $kind) {
    $secret = pendingTotpSecondStep();

    if ($kind === 'reused') {
        $this->post('/login/verify/totp', ['code' => totpCode($secret)]);
        $this->post('/logout');
        $this->post('/login', ['username' => 'pippin', 'password' => 'password']);
    }

    $code = $kind === 'reused' ? totpCode($secret) : totpCode($secret, -10);
    $this->post('/login/verify/totp', ['code' => $code]);

    $throttle = app(LoginThrottle::class);
    expect($throttle->usernameFailures('pippin'))->toBe(1)
        ->and($throttle->ipFailures('127.0.0.1'))->toBe(1);
})->with(['invalid', 'reused']);

it('locks out the password step after 5 failed TOTP codes', function () {
    $secret = pendingTotpSecondStep();

    foreach (range(1, 5) as $attempt) {
        $this->post('/login/verify/totp', ['code' => totpCode($secret, -10)]);
    }

    $this->from('/login')
        ->post('/login', ['username' => 'pippin', 'password' => 'password'])
        ->assertRedirect('/login')
        ->assertSessionHasErrors('username');

    $this->assertGuest();
});

it('rejects even a valid TOTP code after 5 failed codes without counting it', function () {
    $secret = pendingTotpSecondStep();

    foreach (range(1, 5) as $attempt) {
        $this->post('/login/verify/totp', ['code' => totpCode($secret, -10)]);
    }

    $this->from('/login/verify')
        ->post('/login/verify/totp', ['code' => totpCode($secret)])
        ->assertRedirect('/login/verify')
        ->assertSessionHasErrors(['code' => __('auth.throttle', [
            'seconds' => app(LoginThrottle::class)->secondsUntilUnlocked('pippin', '127.0.0.1'),
        ])]);

    $this->assertGuest();
    expect(app(LoginThrottle::class)->usernameFailures('pippin'))->toBe(5);
});

it('still accepts a valid TOTP code after 4 failed codes', function () {
    $secret = pendingTotpSecondStep();

    foreach (range(1, 4) as $attempt) {
        $this->post('/login/verify/totp', ['code' => totpCode($secret, -10)]);
    }

    $this->post('/login/verify/totp', ['code' => totpCode($secret)])->assertRedirect('/');

    $this->assertAuthenticatedAs(User::firstWhere('username', 'pippin'));
});
