<?php

use App\Models\RealmMembership;
use App\Models\User;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Create a member with the given role and no second factor.
 */
function memberWithoutFactor(RealmRole $role): User
{
    $user = User::factory()->create(['username' => 'frodo']);
    RealmMembership::factory()->create(['user_id' => $user->id, 'role' => $role]);

    return $user;
}

it('sends a member without a factor to Account Security once after sign-in, with a skip link', function () {
    memberWithoutFactor(RealmRole::Contributor);

    $this->post('/login', ['username' => 'frodo', 'password' => 'password'])
        ->assertRedirect('/account/security');

    $this->get('/account/security')
        ->assertOk()
        ->assertSee('Skip for now')
        ->assertSee('href="'.url('/').'"', false);
});

it('sends the skip link to the page the member was going to', function () {
    memberWithoutFactor(RealmRole::ReaderAll);

    $this->get('/account/security/recovery-codes')->assertRedirect('/login');
    $this->post('/login', ['username' => 'frodo', 'password' => 'password'])
        ->assertRedirect('/account/security');

    $this->get('/account/security')->assertSee('href="'.url('/account/security/recovery-codes').'"', false);
});

it('shows the prompt once and not on later visits', function () {
    memberWithoutFactor(RealmRole::Contributor);

    $this->post('/login', ['username' => 'frodo', 'password' => 'password']);
    $this->get('/account/security')->assertSee('Skip for now');
    $this->get('/account/security')->assertDontSee('Skip for now');
    $this->get('/')->assertOk();
});

it('does not prompt a member who has a confirmed factor', function () {
    $user = memberWithoutFactor(RealmRole::Contributor);
    $user->forceFill(['totp_secret' => 'JBSWY3DPEHPK3PXP', 'totp_confirmed_at' => now()])->save();

    $this->post('/login', ['username' => 'frodo', 'password' => 'password'])
        ->assertRedirect('/login/verify');
});

it('does not show the prompt on Account Security without a sign-in prompt', function () {
    $this->actingAs(memberWithoutFactor(RealmRole::Contributor))
        ->get('/account/security')
        ->assertOk()
        ->assertDontSee('Skip for now');
});
