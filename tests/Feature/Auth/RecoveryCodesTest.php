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
