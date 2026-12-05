<?php

use App\Models\User;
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

it('never returns a subject-only member, whatever username and password are posted', function (string $username, string $password) {
    User::factory()->create(['name' => 'Frodo', 'username' => null, 'password' => null]);

    expect(app(PasswordVerifier::class)->verify($username, $password))->toBeNull();
})->with([
    'empty username and password' => ['', ''],
    'empty username, any password' => ['', 'password'],
    'their name as username, empty password' => ['Frodo', ''],
    'their name as username, any password' => ['Frodo', 'password'],
]);

it('never returns a user with a username but no password, whatever password is posted', function (string $password) {
    User::factory()->create(['username' => 'samwise', 'password' => null]);

    expect(app(PasswordVerifier::class)->verify('samwise', $password))->toBeNull();
})->with([
    'empty password' => [''],
    'any password' => ['password'],
]);

it('checks a user without a password against the dummy hash, so timing matches an unknown username', function () {
    User::factory()->create(['username' => 'samwise', 'password' => null]);
    $hasher = Mockery::mock(app('hash'));
    Hash::swap($hasher);
    $hasher->shouldReceive('check')
        ->once()
        ->withArgs(fn (string $value, ?string $hashed) => $value === 'password' && password_get_info((string) $hashed)['algoName'] !== 'unknown')
        ->andReturnFalse();

    expect(app(PasswordVerifier::class)->verify('samwise', 'password'))->toBeNull();
});
