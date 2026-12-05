<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

it('creates a global admin with a hashed password, named after their username', function () {
    $this->artisan('ithildin:create-admin')
        ->expectsQuestion('Username', 'frodo')
        ->expectsQuestion('Password (min 12 characters)', 'a-long-secret-1')
        ->expectsQuestion('Confirm password', 'a-long-secret-1')
        ->assertSuccessful();

    $user = User::where('username', 'frodo')->sole();
    expect($user->is_global_admin)->toBeTrue();
    expect($user->name)->toBe('frodo');
    expect(Hash::check('a-long-secret-1', $user->password))->toBeTrue();
});

it('exits non-zero and creates nothing when a global admin already exists', function () {
    User::factory()->globalAdmin()->create();

    $this->artisan('ithildin:create-admin')->assertFailed();

    expect(User::where('is_global_admin', true)->count())->toBe(1);
});

it('creates another global admin with --force', function () {
    User::factory()->globalAdmin()->create();

    $this->artisan('ithildin:create-admin --force')
        ->expectsQuestion('Username', 'sam')
        ->expectsQuestion('Password (min 12 characters)', 'a-long-secret-1')
        ->expectsQuestion('Confirm password', 'a-long-secret-1')
        ->assertSuccessful();

    expect(User::where('is_global_admin', true)->count())->toBe(2);
});

it('rejects a password shorter than 12 characters', function () {
    $this->artisan('ithildin:create-admin')
        ->expectsQuestion('Username', 'frodo')
        ->expectsQuestion('Password (min 12 characters)', 'short')
        ->expectsQuestion('Confirm password', 'short')
        ->assertFailed();

    expect(User::count())->toBe(0);
});

it('rejects a password confirmation that does not match', function () {
    $this->artisan('ithildin:create-admin')
        ->expectsQuestion('Username', 'frodo')
        ->expectsQuestion('Password (min 12 characters)', 'a-long-secret-1')
        ->expectsQuestion('Confirm password', 'a-long-secret-2')
        ->assertFailed();

    expect(User::count())->toBe(0);
});

it('rejects a username that is already taken', function () {
    User::factory()->create(['username' => 'frodo']);

    $this->artisan('ithildin:create-admin')
        ->expectsQuestion('Username', 'frodo')
        ->expectsQuestion('Password (min 12 characters)', 'a-long-secret-1')
        ->expectsQuestion('Confirm password', 'a-long-secret-1')
        ->assertFailed();

    expect(User::where('is_global_admin', true)->count())->toBe(0);
});

it('never prints the password', function () {
    $this->artisan('ithildin:create-admin')
        ->expectsQuestion('Username', 'frodo')
        ->expectsQuestion('Password (min 12 characters)', 'a-long-secret-1')
        ->expectsQuestion('Confirm password', 'a-long-secret-1')
        ->doesntExpectOutputToContain('a-long-secret-1')
        ->assertSuccessful();
});

it('stores the username without surrounding whitespace', function () {
    $this->artisan('ithildin:create-admin')
        ->expectsQuestion('Username', '  merry  ')
        ->expectsQuestion('Password (min 12 characters)', 'a-long-secret-1')
        ->expectsQuestion('Confirm password', 'a-long-secret-1')
        ->assertSuccessful();

    expect(User::where('username', 'merry')->exists())->toBeTrue();
});
