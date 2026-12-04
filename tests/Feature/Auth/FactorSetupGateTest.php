<?php

use App\Models\User;
use App\Security\PendingSecondStep;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Create a global admin without any confirmed second factor and pass the password step for them.
 */
function adminPastPasswordStepWithoutFactor(): User
{
    $admin = User::factory()->globalAdmin()->create(['username' => 'gandalf']);

    test()->post('/login', ['username' => 'gandalf', 'password' => 'password']);

    return $admin;
}

it('leaves a global admin without a confirmed factor signed out and sends them to factor setup', function () {
    $admin = User::factory()->globalAdmin()->create(['username' => 'gandalf']);

    $this->post('/login', ['username' => 'gandalf', 'password' => 'password'])
        ->assertRedirect('/login/setup')
        ->assertSessionHas(PendingSecondStep::SESSION_KEY.'.user_id', $admin->id);

    $this->assertGuest();
});

it('shows factor setup to a global admin who passed the password step without a factor', function () {
    adminPastPasswordStepWithoutFactor();

    $this->get('/login/setup')->assertOk();
    $this->assertGuest();
});

it('sends a visitor without a pending password step from factor setup back to sign-in', function () {
    $this->get('/login/setup')->assertRedirect('/login');
});
