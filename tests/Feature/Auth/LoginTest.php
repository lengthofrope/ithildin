<?php

use App\Models\User;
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

it('signs in with the correct password', function () {
    $user = User::factory()->create(['username' => 'frodo']);

    $this->post('/login', [
        'username' => 'frodo',
        'password' => 'password',
    ])->assertRedirect('/');

    $this->assertAuthenticatedAs($user);
});
