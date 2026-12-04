<?php

use App\Models\User;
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
