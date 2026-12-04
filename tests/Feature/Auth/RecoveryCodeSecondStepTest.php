<?php

use App\Models\User;
use App\Security\LoginThrottle;
use App\Security\PendingSecondStep;
use App\Security\RecoveryCodes;
use App\Security\TotpFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Create a user with confirmed TOTP and recovery codes, pass the password step and return the codes.
 *
 * @return list<string>
 */
function pendingRecoveryCodeSecondStep(): array
{
    $user = User::factory()->create(['username' => 'merry']);
    $secret = app(TotpFactor::class)->setUp($user);
    app(TotpFactor::class)->confirm($user, totpCode($secret));
    $codes = app(RecoveryCodes::class)->generate($user);

    test()->post('/login', ['username' => 'merry', 'password' => 'password']);

    return $codes;
}

it('completes the sign-in with a recovery code in a fresh session without the pending step', function () {
    $codes = pendingRecoveryCodeSecondStep();
    $sessionId = session()->getId();

    $this->post('/login/verify/recovery-code', ['recovery_code' => strtoupper($codes[0])])->assertRedirect('/');

    $this->assertAuthenticatedAs(User::firstWhere('username', 'merry'));
    expect(session()->has(PendingSecondStep::SESSION_KEY))->toBeFalse()
        ->and(session()->getId())->not->toBe($sessionId);
});

it('rejects a used or unknown recovery code, keeps the user signed out and counts a failed attempt', function (string $kind) {
    $codes = pendingRecoveryCodeSecondStep();

    if ($kind === 'used') {
        $this->post('/login/verify/recovery-code', ['recovery_code' => $codes[0]]);
        $this->post('/logout');
        $this->post('/login', ['username' => 'merry', 'password' => 'password']);
    }

    $this->from('/login/verify')
        ->post('/login/verify/recovery-code', ['recovery_code' => $kind === 'used' ? $codes[0] : 'abcde-fghjk'])
        ->assertRedirect('/login/verify')
        ->assertSessionHasErrors('recovery_code');

    $this->assertGuest();
    expect(app(LoginThrottle::class)->usernameFailures('merry'))->toBe(1)
        ->and(app(LoginThrottle::class)->ipFailures('127.0.0.1'))->toBe(1);
})->with(['used', 'unknown']);

it('rejects even a valid recovery code during a lockout without using it up', function () {
    $codes = pendingRecoveryCodeSecondStep();

    foreach (range(1, 5) as $attempt) {
        $this->post('/login/verify/recovery-code', ['recovery_code' => 'abcde-fghjk']);
    }

    $this->post('/login/verify/recovery-code', ['recovery_code' => $codes[0]])
        ->assertSessionHasErrors('recovery_code');

    $this->assertGuest();
    expect(app(RecoveryCodes::class)->remaining(User::firstWhere('username', 'merry')))->toBe(10)
        ->and(app(LoginThrottle::class)->usernameFailures('merry'))->toBe(5);
});

it('sends a visitor without a pending password step from recovery code verification back to sign-in', function () {
    $this->post('/login/verify/recovery-code', ['recovery_code' => 'abcde-fghjk'])->assertRedirect('/login');

    $this->assertGuest();
});

it('reports the remaining recovery codes on the second step screen', function () {
    $codes = pendingRecoveryCodeSecondStep();
    $this->post('/login/verify/recovery-code', ['recovery_code' => $codes[0]]);
    $this->post('/logout');
    $this->post('/login', ['username' => 'merry', 'password' => 'password']);

    $this->get('/login/verify')->assertOk()->assertViewHas('remainingRecoveryCodes', 9);
});
