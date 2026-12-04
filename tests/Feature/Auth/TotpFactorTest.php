<?php

use App\Models\User;
use App\Security\SecondFactors;
use App\Security\TotpFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;

uses(RefreshDatabase::class);

it('stores a new secret encrypted at rest without making it a factor yet', function () {
    $user = User::factory()->create();

    $secret = app(TotpFactor::class)->setUp($user);

    $user->refresh();
    $stored = DB::table('users')->where('id', $user->id)->value('totp_secret');

    expect($secret)->toMatch('/^[A-Z2-7]{32}$/')
        ->and($user->totp_secret)->toBe($secret)
        ->and($stored)->not->toContain($secret)
        ->and($user->totp_confirmed_at)->toBeNull()
        ->and(app(SecondFactors::class)->hasConfirmed($user))->toBeFalse();
});

it('confirms the secret with a valid code, which makes it a factor', function () {
    $user = User::factory()->create();
    $secret = app(TotpFactor::class)->setUp($user);

    $confirmed = app(TotpFactor::class)->confirm($user, totpCode($secret));

    $user->refresh();

    expect($confirmed)->toBeTrue()
        ->and($user->totp_confirmed_at)->not->toBeNull()
        ->and(app(SecondFactors::class)->hasConfirmed($user))->toBeTrue();
});

it('remembers the time step of the confirmation code, so it cannot be used again', function () {
    $user = User::factory()->create();
    $secret = app(TotpFactor::class)->setUp($user);

    $step = (new Google2FA())->getTimestamp();

    app(TotpFactor::class)->confirm($user, (new Google2FA())->oathTotp($secret, $step));

    expect($user->refresh()->totp_last_used_step)->toBe($step);
});

it('accepts a confirmation code typed with spaces', function () {
    $user = User::factory()->create();
    $secret = app(TotpFactor::class)->setUp($user);
    $code = totpCode($secret);

    expect(app(TotpFactor::class)->confirm($user, ' '.substr($code, 0, 3).' '.substr($code, 3).' '))->toBeTrue();
});

it('rejects a confirmation code that does not belong to the current time', function (string $kind) {
    $user = User::factory()->create();
    $secret = app(TotpFactor::class)->setUp($user);
    $code = $kind === 'old code' ? totpCode($secret, -10) : 'abcdef';

    expect(app(TotpFactor::class)->confirm($user, $code))->toBeFalse()
        ->and($user->refresh()->totp_confirmed_at)->toBeNull()
        ->and($user->totp_last_used_step)->toBeNull();
})->with(['old code', 'not a code']);

it('rejects a confirmation for a user who has no secret', function () {
    $user = User::factory()->create();

    expect(app(TotpFactor::class)->confirm($user, '123456'))->toBeFalse()
        ->and($user->refresh()->totp_confirmed_at)->toBeNull();
});

it('resets a confirmed secret to a new one that needs its own confirmation', function () {
    $user = User::factory()->create();
    $oldSecret = app(TotpFactor::class)->setUp($user);
    app(TotpFactor::class)->confirm($user, totpCode($oldSecret));

    $newSecret = app(TotpFactor::class)->setUp($user);

    expect($newSecret)->not->toBe($oldSecret)
        ->and(app(SecondFactors::class)->hasConfirmed($user->refresh()))->toBeFalse()
        ->and(app(TotpFactor::class)->confirm($user, totpCode($newSecret)))->toBeTrue();
});

it('keeps the secret out of the serialised user', function () {
    $user = User::factory()->create();
    app(TotpFactor::class)->setUp($user);

    expect($user->refresh()->toArray())->not->toHaveKey('totp_secret');
});
