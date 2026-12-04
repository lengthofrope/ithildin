<?php

use App\Models\User;
use App\Security\PendingSecondStep;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Create a user whose TOTP factor is confirmed.
 */
function userWithConfirmedTotp(): User
{
    return User::factory()->create([
        'username' => 'frodo',
        'totp_secret' => 'JBSWY3DPEHPK3PXP',
        'totp_confirmed_at' => now(),
    ]);
}

it('leaves a user with a confirmed factor signed out and sends them to the second step', function () {
    $user = userWithConfirmedTotp();

    $this->post('/login', ['username' => 'frodo', 'password' => 'password'])
        ->assertRedirect('/login/verify')
        ->assertSessionHas(PendingSecondStep::SESSION_KEY.'.user_id', $user->id);

    $this->assertGuest();
});
