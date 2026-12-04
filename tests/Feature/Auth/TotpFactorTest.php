<?php

use App\Models\User;
use App\Security\SecondFactors;
use App\Security\TotpFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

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
