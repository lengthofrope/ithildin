<?php

use App\Invitations\Invitations;
use App\Models\Invitation;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Realms\ActiveRealmResolver;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use App\Security\PendingSecondStep;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Invite Sam to a realm named Family with the role through a global admin and return the plain token.
 */
function acceptPageToken(RealmRole $role = RealmRole::Contributor): string
{
    return app(Invitations::class)->create(
        User::factory()->globalAdmin()->create(),
        Realm::query()->firstOrCreate(['name' => 'Family']),
        $role,
        'Sam Jansen',
        'brother',
    );
}

/**
 * The form fields a visitor posts to accept an invitation.
 *
 * @return array<string, string>
 */
function acceptPageForm(string $username = 'sam'): array
{
    return [
        'username' => $username,
        'password' => 'a-long-enough-password',
        'password_confirmation' => 'a-long-enough-password',
    ];
}

it('creates the user, signs them in and prompts once for a second factor with a skip link to home', function () {
    $token = acceptPageToken();

    $this->post("/invitations/{$token}", acceptPageForm())
        ->assertRedirect('/account/security')
        ->assertSessionHas('factorPromptSkipUrl', url('/'));

    $user = User::query()->where('username', 'sam')->sole();
    $this->assertAuthenticatedAs($user);
    expect(RealmMembership::where('user_id', $user->id)->sole()->role)->toBe(RealmRole::Contributor);
});

it('leaves an invited realm admin signed out and sends them to forced factor setup', function () {
    $token = acceptPageToken(RealmRole::RealmAdmin);

    $this->post("/invitations/{$token}", acceptPageForm())
        ->assertRedirect('/login/setup')
        ->assertSessionHas(PendingSecondStep::SESSION_KEY.'.setup_required', true)
        ->assertSessionHas(PendingSecondStep::SESSION_KEY.'.user_id', User::query()->where('username', 'sam')->sole()->id);

    $this->assertGuest();
    $this->get('/')->assertRedirect('/login/setup');
});

it('answers an unusable token with the no longer valid page and creates nothing', function () {
    $token = acceptPageToken();
    Invitation::query()->sole()->update(['expires_at' => now()->subSecond()]);

    $this->post("/invitations/{$token}", acceptPageForm())
        ->assertGone()
        ->assertSee('This invitation is no longer valid.');

    $this->assertGuest();
    expect(User::query()->where('username', 'sam')->exists())->toBeFalse();
});

it('refuses a password confirmation that does not match and leaves the invitation usable', function () {
    $token = acceptPageToken();

    $this->from("/invitations/{$token}")
        ->post("/invitations/{$token}", [...acceptPageForm(), 'password_confirmation' => 'something-else-entirely'])
        ->assertRedirect("/invitations/{$token}")
        ->assertSessionHasErrors('password');

    $this->assertGuest();
    expect(User::query()->where('username', 'sam')->exists())->toBeFalse()
        ->and(Invitation::query()->sole()->isUsable())->toBeTrue();
});

it('shows a taken username as a form error and leaves the invitation usable', function () {
    $token = acceptPageToken();
    User::factory()->create(['username' => 'sam']);

    $this->from("/invitations/{$token}")
        ->post("/invitations/{$token}", acceptPageForm())
        ->assertRedirect("/invitations/{$token}")
        ->assertSessionHasErrors('username');

    $this->assertGuest();
    expect(Invitation::query()->sole()->isUsable())->toBeTrue();
});

/**
 * A user signed in with a membership of another realm only.
 */
function signedInElsewhere(): User
{
    $user = User::factory()->create(['username' => 'frodo']);
    app(MembershipManager::class)->add($user, Realm::factory()->create(['name' => 'Shire']), RealmRole::Contributor);
    test()->actingAs($user);

    return $user;
}

it('lets a signed-in user join with their account and makes the joined realm active', function () {
    $token = acceptPageToken(RealmRole::ReaderAll);
    $user = signedInElsewhere();

    $this->post("/invitations/{$token}")->assertRedirect('/');

    $this->assertAuthenticatedAs($user);
    $family = Realm::query()->where('name', 'Family')->sole();
    expect(RealmMembership::where('user_id', $user->id)->where('realm_id', $family->id)->sole()->role)->toBe(RealmRole::ReaderAll)
        ->and(app(ActiveRealmResolver::class)->resolve($user->fresh())->id)->toBe($family->id)
        ->and(Invitation::query()->sole()->accepted_by_id)->toBe($user->id);
});

it('refuses a signed-in user who is already a member, shows why on the invitation page and changes nothing', function () {
    $token = acceptPageToken(RealmRole::RealmAdmin);
    $user = signedInElsewhere();
    $family = Realm::query()->where('name', 'Family')->sole();
    app(MembershipManager::class)->add($user, $family, RealmRole::ReaderOwn);

    $this->from("/invitations/{$token}")
        ->followingRedirects()
        ->post("/invitations/{$token}")
        ->assertOk()
        ->assertSee('<p class="form__error" role="alert">You are already a member of this realm.</p>', false);

    expect(RealmMembership::where('user_id', $user->id)->where('realm_id', $family->id)->sole()->role)->toBe(RealmRole::ReaderOwn)
        ->and(Invitation::query()->sole()->isUsable())->toBeTrue();
});

it('sends a refused signed-in user back to the invitation page wherever they posted from', function () {
    $token = acceptPageToken(RealmRole::RealmAdmin);
    $user = signedInElsewhere();
    app(MembershipManager::class)->add($user, Realm::query()->where('name', 'Family')->sole(), RealmRole::ReaderOwn);

    $this->from('/account/security')
        ->post("/invitations/{$token}")
        ->assertRedirect("/invitations/{$token}")
        ->assertSessionHasErrors(['invitation' => 'You are already a member of this realm.']);
});

it('throttles posts to the invitation routes to 20 requests a minute', function () {
    foreach (range(1, 20) as $attempt) {
        $this->post('/invitations/guessed-token-'.$attempt, acceptPageForm())->assertGone();
    }

    $this->post('/invitations/guessed-token-21', acceptPageForm())->assertTooManyRequests();
});
