<?php

use App\Models\User;
use App\Security\PendingSecondStep;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('signs an authenticated user out with a new session and CSRF token', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->withSession(['visited' => true]);
    $sessionIdBefore = session()->getId();
    $tokenBefore = session()->token();

    $this->post('/logout')->assertRedirect('/login');

    $this->assertGuest();
    expect(session()->getId())->not->toBe($sessionIdBefore)
        ->and(session()->token())->not->toBe($tokenBefore)
        ->and(session()->has('visited'))->toBeFalse();
});

it('drops the pending second step on logout', function () {
    User::factory()->create([
        'username' => 'frodo',
        'totp_secret' => 'JBSWY3DPEHPK3PXP',
        'totp_confirmed_at' => now(),
    ]);
    $this->post('/login', ['username' => 'frodo', 'password' => 'password'])->assertRedirect('/login/verify');

    $this->post('/logout')->assertRedirect('/login');

    $this->assertGuest();
    expect(session()->has(PendingSecondStep::SESSION_KEY))->toBeFalse();
    $this->get('/login/verify')->assertRedirect('/login');
});

it('ends the forced factor setup of a global admin on logout', function () {
    User::factory()->globalAdmin()->create(['username' => 'gandalf']);
    $this->post('/login', ['username' => 'gandalf', 'password' => 'password'])->assertRedirect('/login/setup');

    $this->post('/logout')->assertRedirect('/login');

    $this->assertGuest();
    expect(session()->has(PendingSecondStep::SESSION_KEY))->toBeFalse();
    $this->get('/')->assertRedirect('/login');
});
