<?php

use App\Models\User;
use App\Security\RecoveryCodes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('generates 10 distinct codes and stores only their hashes', function () {
    $user = User::factory()->create();

    $codes = app(RecoveryCodes::class)->generate($user);

    $stored = DB::table('recovery_codes')->where('user_id', $user->id)->pluck('code_hash');

    expect($codes)->toHaveCount(10)
        ->and(array_unique($codes))->toHaveCount(10)
        ->and($stored)->toHaveCount(10);

    foreach ($codes as $code) {
        expect($stored->implode(' '))->not->toContain($code)
            ->and($stored->implode(' '))->not->toContain(str_replace('-', '', $code));
    }
});

it('accepts each recovery code once', function () {
    $user = User::factory()->create();
    $codes = app(RecoveryCodes::class)->generate($user);

    expect(app(RecoveryCodes::class)->use($user, $codes[3]))->toBeTrue()
        ->and(app(RecoveryCodes::class)->use($user, $codes[3]))->toBeFalse()
        ->and(app(RecoveryCodes::class)->use($user, $codes[4]))->toBeTrue();
});

it('accepts a recovery code typed in upper case, with spaces or without its hyphen', function (callable $typed) {
    $user = User::factory()->create();
    $code = app(RecoveryCodes::class)->generate($user)[0];

    expect(app(RecoveryCodes::class)->use($user, $typed($code)))->toBeTrue();
})->with([
    'upper case' => fn (string $code) => strtoupper($code),
    'surrounding and inner spaces' => fn (string $code) => ' '.str_replace('-', ' ', $code)."\t",
    'without hyphen' => fn (string $code) => str_replace('-', '', $code),
]);

it('rejects an unknown, empty or another user\'s recovery code', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    app(RecoveryCodes::class)->generate($user);
    $othersCode = app(RecoveryCodes::class)->generate($other)[0];

    expect(app(RecoveryCodes::class)->use($user, 'abcde-fghjk'))->toBeFalse()
        ->and(app(RecoveryCodes::class)->use($user, '  '))->toBeFalse()
        ->and(app(RecoveryCodes::class)->use($user, $othersCode))->toBeFalse()
        ->and(app(RecoveryCodes::class)->remaining($other))->toBe(10);
});

it('counts the remaining unused recovery codes', function () {
    $user = User::factory()->create();

    expect(app(RecoveryCodes::class)->remaining($user))->toBe(0);

    $codes = app(RecoveryCodes::class)->generate($user);
    app(RecoveryCodes::class)->use($user, $codes[0]);
    app(RecoveryCodes::class)->use($user, $codes[1]);

    expect(app(RecoveryCodes::class)->remaining($user))->toBe(8);
});

it('invalidates every earlier recovery code when the codes are regenerated', function () {
    $user = User::factory()->create();
    $old = app(RecoveryCodes::class)->generate($user);
    app(RecoveryCodes::class)->use($user, $old[0]);

    $new = app(RecoveryCodes::class)->generate($user);

    foreach (array_slice($old, 1) as $code) {
        expect(app(RecoveryCodes::class)->use($user, $code))->toBeFalse();
    }

    expect(app(RecoveryCodes::class)->remaining($user))->toBe(10)
        ->and(app(RecoveryCodes::class)->use($user, $new[0]))->toBeTrue();
});
