<?php

use App\Security\PasswordVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

it('still checks the password against a hash for an unknown username, so timing is comparable', function () {
    $hasher = Mockery::mock(app('hash'));
    Hash::swap($hasher);
    $hasher->shouldReceive('check')
        ->once()
        ->withArgs(fn (string $value, ?string $hashed) => $value === 'not-the-password' && password_get_info((string) $hashed)['algoName'] !== 'unknown')
        ->andReturnFalse();

    expect(app(PasswordVerifier::class)->verify('sauron', 'not-the-password'))->toBeNull();
});
