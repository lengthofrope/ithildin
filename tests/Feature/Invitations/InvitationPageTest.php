<?php

use App\Invitations\Invitations;
use App\Models\Realm;
use App\Models\User;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Invite Sam to a realm named Family as contributor through a global admin and return the plain token.
 */
function invitationPageToken(): string
{
    return app(Invitations::class)->create(
        User::factory()->globalAdmin()->create(),
        Realm::factory()->create(['name' => 'Family']),
        RealmRole::Contributor,
        'Sam Jansen',
        'brother',
    );
}

it('shows a visitor the accept form for a usable invitation', function () {
    $token = invitationPageToken();

    $this->get("/invitations/{$token}")
        ->assertOk()
        ->assertSee('Family')
        ->assertSee('action="'.url("/invitations/{$token}").'"', false)
        ->assertSee('name="username"', false)
        ->assertSee('name="password"', false)
        ->assertSee('name="password_confirmation"', false);
});

it('shows a signed-in user a button to join the realm with their account instead of the form', function () {
    $token = invitationPageToken();

    $this->actingAs(User::factory()->create())
        ->get("/invitations/{$token}")
        ->assertOk()
        ->assertSee('action="'.url("/invitations/{$token}").'"', false)
        ->assertSee('<button class="button button--primary" type="submit">Join Family</button>', false)
        ->assertDontSee('name="username"', false)
        ->assertDontSee('name="password"', false);
});
