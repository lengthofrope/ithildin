<?php

use App\Invitations\Invitations;
use App\Models\Invitation;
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
        Realm::query()->firstOrCreate(['name' => 'Family']),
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

it('tells a signed-in user which account will join and offers to sign out', function () {
    $token = invitationPageToken();

    $this->actingAs(User::factory()->create(['username' => 'kim']))
        ->get("/invitations/{$token}")
        ->assertOk()
        ->assertSee('You are signed in as kim.')
        ->assertSee('This invitation is for Sam Jansen.')
        ->assertSee('action="'.route('logout').'"', false)
        ->assertSee('Not you? Sign out, then open the link again to accept with a new account.');
});

it('shows a visitor neither a signed-in account nor a sign-out form', function () {
    $token = invitationPageToken();

    $this->get("/invitations/{$token}")
        ->assertOk()
        ->assertDontSee('You are signed in as')
        ->assertDontSee('action="'.route('logout').'"', false)
        ->assertDontSee('Not you?');
});

/**
 * The page body without the per-session CSRF token, so pages from different requests can be compared.
 */
function invitationPageWithoutCsrf(string $body): string
{
    return preg_replace('/<meta name="csrf-token" content="[^"]*">/', '', $body);
}

it('shows the same no longer valid page for an unknown, expired, revoked or accepted token', function () {
    $expired = invitationPageToken();
    Invitation::query()->latest('id')->first()->update(['expires_at' => now()->subSecond()]);

    $revoked = invitationPageToken();
    $invitation = Invitation::query()->latest('id')->first();
    app(Invitations::class)->revoke($invitation->inviter, $invitation);

    $accepted = invitationPageToken();
    app(Invitations::class)->accept($accepted, 'sam', 'a-long-enough-password');

    $pages = collect(['unknown-token', $expired, $revoked, $accepted])->map(function (string $token): string {
        $response = $this->get("/invitations/{$token}")
            ->assertGone()
            ->assertSee('This invitation is no longer valid.')
            ->assertDontSee('Family')
            ->assertDontSee('Sam Jansen');

        return invitationPageWithoutCsrf($response->getContent());
    });

    expect($pages->unique())->toHaveCount(1);
});

it('throttles the invitation page to 20 requests a minute', function () {
    foreach (range(1, 20) as $attempt) {
        $this->get('/invitations/guessed-token-'.$attempt)->assertGone();
    }

    $this->get('/invitations/guessed-token-21')->assertTooManyRequests();
});
