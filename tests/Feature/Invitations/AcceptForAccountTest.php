<?php

use App\Invitations\InvitationRefused;
use App\Invitations\InvitationUnavailable;
use App\Invitations\Invitations;
use App\Models\Invitation;
use App\Models\MembershipEvent;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Realms\MemberAdministration;
use App\Realms\MembershipAction;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Invite Sam to the realm as contributor through a global admin, remove the creation event so only accept events remain, and return the plain token.
 */
function accountInvitationToken(Realm $realm): string
{
    $token = app(Invitations::class)->create(
        User::factory()->globalAdmin()->create(),
        $realm,
        RealmRole::Contributor,
        'Sam Jansen',
        'brother',
    );
    MembershipEvent::query()->delete();

    return $token;
}

/**
 * A signed-in user who is a member of another realm only.
 */
function signedInMemberElsewhere(): User
{
    $user = User::factory()->create(['username' => 'sam']);
    app(MembershipManager::class)->add($user, Realm::factory()->create(), RealmRole::ReaderAll);

    return $user;
}

/**
 * Snapshot the rows an accept may write, so a refused accept can be shown to have written nothing.
 *
 * @return array<string, mixed>
 */
function accountAcceptSnapshot(): array
{
    return [
        'users' => User::query()->orderBy('id')->get(['id', 'username', 'password'])->toArray(),
        'memberships' => RealmMembership::query()->orderBy('id')->get(['id', 'user_id', 'realm_id', 'role', 'relation', 'is_default'])->toArray(),
        'events' => MembershipEvent::count(),
        'invitations' => Invitation::query()->get(['id', 'accepted_at', 'accepted_by_id', 'revoked_at'])->toArray(),
    ];
}

it('adds the signed-in user to the realm with the invited role and relation without creating a user', function () {
    $realm = Realm::factory()->create();
    $token = accountInvitationToken($realm);
    $user = signedInMemberElsewhere();
    $usersBefore = User::count();

    $membership = app(Invitations::class)->acceptForAccount($token, $user);

    $stored = RealmMembership::where('user_id', $user->id)->where('realm_id', $realm->id)->sole();
    expect($membership->id)->toBe($stored->id)
        ->and($stored->role)->toBe(RealmRole::Contributor)
        ->and($stored->relation)->toBe('brother')
        ->and($stored->is_default)->toBeFalse()
        ->and(User::count())->toBe($usersBefore)
        ->and($user->fresh()->name)->not->toBe('Sam Jansen');
});

it('marks the invitation accepted by the signed-in user and logs joined', function () {
    $this->freezeSecond();
    $realm = Realm::factory()->create();
    $token = accountInvitationToken($realm);
    $user = signedInMemberElsewhere();

    app(Invitations::class)->acceptForAccount($token, $user);

    $invitation = Invitation::sole();
    $event = MembershipEvent::sole();
    expect($invitation->accepted_at?->equalTo(now()))->toBeTrue()
        ->and($invitation->accepted_by_id)->toBe($user->id)
        ->and($event->action)->toBe(MembershipAction::Joined)
        ->and($event->realm_id)->toBe($realm->id)
        ->and($event->actor_id)->toBe($user->id)
        ->and($event->subject_id)->toBe($user->id)
        ->and($event->invitation_id)->toBe($invitation->id)
        ->and($event->old_role)->toBeNull()
        ->and($event->new_role)->toBe(RealmRole::Contributor);
});

it('refuses a user who is already a member of the realm, changes nothing and leaves the invitation usable', function () {
    $realm = Realm::factory()->create();
    $token = accountInvitationToken($realm);
    $user = signedInMemberElsewhere();
    app(MembershipManager::class)->add($user, $realm, RealmRole::ReaderOwn);
    $before = accountAcceptSnapshot();

    expect(fn () => app(Invitations::class)->acceptForAccount($token, $user))
        ->toThrow(InvitationRefused::class, 'You are already a member of this realm.');

    expect(accountAcceptSnapshot())->toBe($before)
        ->and(Invitation::sole()->isUsable())->toBeTrue();
});

it('refuses an unusable token with the one unavailable error and adds nothing', function (Closure $makeUnusable) {
    $realm = Realm::factory()->create();
    $token = $makeUnusable(accountInvitationToken($realm));
    $user = signedInMemberElsewhere();
    $before = accountAcceptSnapshot();

    expect(fn () => app(Invitations::class)->acceptForAccount($token, $user))
        ->toThrow(InvitationUnavailable::class, 'This invitation is no longer valid.');

    expect(accountAcceptSnapshot())->toBe($before);
})->with([
    'expired' => [function (string $token): string {
        test()->travel(7)->days();

        return $token;
    }],
    'already accepted' => [function (string $token): string {
        app(Invitations::class)->accept($token, 'first', 'correct horse battery');
        MembershipEvent::query()->delete();

        return $token;
    }],
    'unknown' => [fn (string $token): string => $token.'x'],
]);

it('refuses an invitation that gives a subject-only member credentials and leaves it usable for them', function () {
    $realm = Realm::factory()->create();
    $admin = User::factory()->globalAdmin()->create();
    $subject = app(MemberAdministration::class)->addSubject($admin, $realm, 'Oma Jansen', 'grandmother');
    $token = app(Invitations::class)->createForSubject($admin, $subject, $realm, RealmRole::ReaderAll);
    $user = signedInMemberElsewhere();
    $before = accountAcceptSnapshot();

    expect(fn () => app(Invitations::class)->acceptForAccount($token, $user))
        ->toThrow(InvitationRefused::class, 'This invitation is for someone else.');

    expect(accountAcceptSnapshot())->toBe($before)
        ->and(Invitation::sole()->isUsable())->toBeTrue();
});

it('adds nothing and leaves the invitation open when the joined event cannot be written', function () {
    $realm = Realm::factory()->create();
    $token = accountInvitationToken($realm);
    $user = signedInMemberElsewhere();
    $before = accountAcceptSnapshot();
    MembershipEvent::creating(fn () => throw new RuntimeException('log unavailable'));

    expect(fn () => app(Invitations::class)->acceptForAccount($token, $user))
        ->toThrow(RuntimeException::class, 'log unavailable');

    expect(accountAcceptSnapshot())->toBe($before);
});
