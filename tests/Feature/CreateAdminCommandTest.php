<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

it('creates a global admin with a hashed password', function () {
    $this->artisan('ithildin:create-admin')
        ->expectsQuestion('Username', 'frodo')
        ->expectsQuestion('Password (min 12 characters)', 'a-long-secret-1')
        ->expectsQuestion('Confirm password', 'a-long-secret-1')
        ->assertSuccessful();

    $user = User::where('username', 'frodo')->sole();
    expect($user->is_global_admin)->toBeTrue();
    expect(Hash::check('a-long-secret-1', $user->password))->toBeTrue();
});
