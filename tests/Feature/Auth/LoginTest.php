<?php

use App\Models\User;
use App\Security\PendingSecondStep;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('shows the sign-in form', function () {
    $this->get('/login')
        ->assertOk()
        ->assertSee('name="username"', false)
        ->assertSee('name="password"', false);
});

it('gives a wrong password and an unknown username the same message on the username field', function (string $username) {
    User::factory()->create(['username' => 'frodo']);

    $this->from('/login')->post('/login', [
        'username' => $username,
        'password' => 'not-the-password',
    ])
        ->assertRedirect('/login')
        ->assertSessionHasErrors(['username' => __('auth.failed')])
        ->assertSessionDoesntHaveErrors(['password']);

    $this->assertGuest();
})->with([
    'wrong password' => 'frodo',
    'unknown username' => 'sauron',
]);

it('does not flash the password back to the form', function () {
    $this->from('/login')->post('/login', [
        'username' => 'sauron',
        'password' => 'not-the-password',
    ])->assertSessionHasInput('username', 'sauron');

    expect(session()->getOldInput('password'))->toBeNull();
});

it('signs a non-admin without factors in directly with a new session', function () {
    $user = User::factory()->create(['username' => 'frodo']);
    $this->withSession(['visited' => true]);
    $sessionIdBefore = session()->getId();

    $this->post('/login', [
        'username' => 'frodo',
        'password' => 'password',
    ])->assertRedirect('/');

    $this->assertAuthenticatedAs($user);
    expect(session()->getId())->not->toBe($sessionIdBefore);
});

it('drops an earlier pending second step when a non-admin without factors signs in directly', function () {
    $other = User::factory()->create([
        'username' => 'sam',
        'totp_secret' => 'JBSWY3DPEHPK3PXP',
        'totp_confirmed_at' => now(),
    ]);
    User::factory()->create(['username' => 'frodo']);
    $this->post('/login', ['username' => 'sam', 'password' => 'password'])
        ->assertSessionHas(PendingSecondStep::SESSION_KEY.'.user_id', $other->id);

    $this->post('/login', ['username' => 'frodo', 'password' => 'password'])
        ->assertRedirect('/')
        ->assertSessionMissing(PendingSecondStep::SESSION_KEY);
});

it('sends a non-admin without factors to the page they wanted before signing in', function () {
    User::factory()->create(['username' => 'frodo']);
    $this->withSession(['url.intended' => url('/notes')]);

    $this->post('/login', ['username' => 'frodo', 'password' => 'password'])
        ->assertRedirect('/notes');
});
