<?php

use App\Models\User;
use App\Security\LoginThrottle;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    User::factory()->create(['username' => 'frodo']);
});

it('counts a wrong password and an unknown username as a failed attempt for the IP and the username', function (string $username) {
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])
        ->post('/login', ['username' => $username, 'password' => 'not-the-password']);

    $throttle = app(LoginThrottle::class);
    expect($throttle->ipFailures('10.0.0.5'))->toBe(1);
    expect($throttle->usernameFailures($username))->toBe(1);
    expect($throttle->ipFailures('10.0.0.6'))->toBe(0);
})->with([
    'wrong password' => 'frodo',
    'unknown username' => 'sauron',
]);

it('counts failures for one username across IPs and letter case together', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])
        ->post('/login', ['username' => 'frodo', 'password' => 'not-the-password']);
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.6'])
        ->post('/login', ['username' => ' FRODO ', 'password' => 'not-the-password']);

    $throttle = app(LoginThrottle::class);
    expect($throttle->usernameFailures('frodo'))->toBe(2);
    expect($throttle->ipFailures('10.0.0.5'))->toBe(1);
    expect($throttle->ipFailures('10.0.0.6'))->toBe(1);
});

it('does not count a correct password as a failed attempt', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])
        ->post('/login', ['username' => 'frodo', 'password' => 'password']);

    $throttle = app(LoginThrottle::class);
    expect($throttle->ipFailures('10.0.0.5'))->toBe(0);
    expect($throttle->usernameFailures('frodo'))->toBe(0);
});
