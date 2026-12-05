<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->frodo = User::factory()->create(['username' => 'frodo']);
});

/**
 * Submit the password step from the given IP address.
 */
function attemptLogin(string $username, string $password, string $ip): \Illuminate\Testing\TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => $ip])
        ->from('/login')
        ->post('/login', ['username' => $username, 'password' => $password]);
}

it('rejects even a correct password from an IP with 5 failures within a minute', function () {
    foreach (['sam', 'merry', 'pippin', 'bilbo', 'gandalf'] as $username) {
        attemptLogin($username, 'not-the-password', '10.0.0.5');
    }

    attemptLogin('frodo', 'password', '10.0.0.5')
        ->assertRedirect('/login')
        ->assertSessionHasErrors('username');

    $this->assertGuest();
});

it('rejects even a correct password for a username with 5 failures from different IPs', function () {
    foreach (['10.0.0.1', '10.0.0.2', '10.0.0.3', '10.0.0.4', '10.0.0.5'] as $ip) {
        attemptLogin('frodo', 'not-the-password', $ip);
    }

    attemptLogin('frodo', 'password', '10.0.0.9')
        ->assertRedirect('/login')
        ->assertSessionHasErrors('username');

    $this->assertGuest();
});

it('still accepts a correct password after 4 failures', function () {
    foreach (['10.0.0.1', '10.0.0.2', '10.0.0.3', '10.0.0.4'] as $ip) {
        attemptLogin('frodo', 'not-the-password', $ip);
    }

    attemptLogin('frodo', 'password', '10.0.0.4')->assertRedirect('/account/security');

    $this->assertAuthenticatedAs($this->frodo);
});

it('keeps the lockout after the one-minute counting window until the lockout period has passed', function () {
    foreach (['10.0.0.1', '10.0.0.2', '10.0.0.3', '10.0.0.4', '10.0.0.5'] as $ip) {
        attemptLogin('frodo', 'not-the-password', $ip);
    }
    $lockout = config('ithildin.login_lockout_seconds');

    $this->travel($lockout - 1)->seconds();
    attemptLogin('frodo', 'password', '10.0.0.9')->assertSessionHasErrors('username');
    $this->assertGuest();

    $this->travel(1)->seconds();
    attemptLogin('frodo', 'password', '10.0.0.9')->assertRedirect('/account/security');
    $this->assertAuthenticatedAs($this->frodo);
});

it('does not lock a username out after one failure for a username that ends in the lockout suffix', function () {
    attemptLogin('frodo:lockout', 'not-the-password', '10.0.0.5');

    attemptLogin('frodo', 'password', '10.0.0.9')->assertRedirect('/account/security');

    $this->assertAuthenticatedAs($this->frodo);
});
