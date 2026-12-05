<?php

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
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

/**
 * A subject-only member of the realm, added by a global admin through member administration.
 */
function subjectOnlyMember(Realm $realm, string $name = 'Mila', ?string $relation = 'daughter'): User
{
    return app(MemberAdministration::class)->addSubject(User::factory()->globalAdmin()->create(), $realm, $name, $relation);
}

it('invites a subject-only member with their own name and relation and logs it with them as subject', function () {
    $realm = Realm::factory()->create();
    $subject = subjectOnlyMember($realm);
    MembershipEvent::query()->delete();
    $admin = User::factory()->globalAdmin()->create();

    $token = app(Invitations::class)->createForSubject($admin, $subject, $realm);

    $invitation = Invitation::sole();
    $event = MembershipEvent::sole();
    expect($invitation->token_hash)->toBe(hash('sha256', $token))
        ->and($invitation->realm_id)->toBe($realm->id)
        ->and($invitation->subject_id)->toBe($subject->id)
        ->and($invitation->role)->toBe(RealmRole::ReaderOwn)
        ->and($invitation->name)->toBe('Mila')
        ->and($invitation->relation)->toBe('daughter')
        ->and($invitation->inviter_id)->toBe($admin->id)
        ->and($event->action)->toBe(MembershipAction::Invited)
        ->and($event->subject_id)->toBe($subject->id)
        ->and($event->invitation_id)->toBe($invitation->id)
        ->and($event->new_role)->toBe(RealmRole::ReaderOwn);
});

it('invites a subject-only member with the role their membership has now', function () {
    $realm = Realm::factory()->create();
    $subject = subjectOnlyMember($realm);
    app(MembershipManager::class)->changeRole($subject, $realm, RealmRole::Contributor);

    app(Invitations::class)->createForSubject(User::factory()->globalAdmin()->create(), $subject, $realm);

    expect(Invitation::sole()->role)->toBe(RealmRole::Contributor);
});

it('refuses to invite a user who already signs in or is not a member of the realm as a subject, and stores nothing', function (Closure $makeUser) {
    $realm = Realm::factory()->create();
    $user = $makeUser($realm);
    MembershipEvent::query()->delete();

    expect(fn () => app(Invitations::class)->createForSubject(User::factory()->globalAdmin()->create(), $user, $realm))
        ->toThrow(AuthorizationException::class);

    expect(Invitation::count())->toBe(0)
        ->and(MembershipEvent::count())->toBe(0);
})->with([
    'a member with credentials' => [function (Realm $realm): User {
        $user = User::factory()->create();
        RealmMembership::factory()->for($user)->for($realm)->create(['role' => RealmRole::ReaderOwn]);

        return $user;
    }],
    'a subject-only member of another realm' => [fn (Realm $realm): User => subjectOnlyMember(Realm::factory()->create())],
]);

/**
 * Invite the subject-only member to sign in through a global admin, remove the events so far, and return the plain token.
 */
function subjectInvitationToken(User $subject, Realm $realm): string
{
    $token = app(Invitations::class)->createForSubject(User::factory()->globalAdmin()->create(), $subject, $realm);
    MembershipEvent::query()->delete();

    return $token;
}

it('gives the subject-only member the chosen credentials and the invited role instead of creating a user', function () {
    $realm = Realm::factory()->create();
    $subject = subjectOnlyMember($realm);
    $token = subjectInvitationToken($subject, $realm);
    $users = User::count();

    $user = app(Invitations::class)->accept($token, 'mila', 'correct horse battery');

    $subject->refresh();
    $membership = RealmMembership::where('user_id', $subject->id)->sole();
    expect($user->id)->toBe($subject->id)
        ->and(User::count())->toBe($users)
        ->and($subject->username)->toBe('mila')
        ->and(Hash::check('correct horse battery', $subject->password))->toBeTrue()
        ->and($subject->name)->toBe('Mila')
        ->and($membership->realm_id)->toBe($realm->id)
        ->and($membership->role)->toBe(RealmRole::ReaderOwn)
        ->and($membership->relation)->toBe('daughter');
});

it('marks the subject invitation accepted by the subject and logs joined from their old role', function () {
    $realm = Realm::factory()->create();
    $subject = subjectOnlyMember($realm);
    $token = subjectInvitationToken($subject, $realm);

    app(Invitations::class)->accept($token, 'mila', 'correct horse battery');

    $invitation = Invitation::sole();
    $event = MembershipEvent::sole();
    expect($invitation->accepted_at)->not->toBeNull()
        ->and($invitation->accepted_by_id)->toBe($subject->id)
        ->and($event->action)->toBe(MembershipAction::Joined)
        ->and($event->actor_id)->toBe($subject->id)
        ->and($event->subject_id)->toBe($subject->id)
        ->and($event->invitation_id)->toBe($invitation->id)
        ->and($event->old_role)->toBe(RealmRole::ReaderOwn)
        ->and($event->new_role)->toBe(RealmRole::ReaderOwn);
});

it('refuses a second subject invitation once the member has credentials and keeps their password', function () {
    $realm = Realm::factory()->create();
    $subject = subjectOnlyMember($realm);
    $first = subjectInvitationToken($subject, $realm);
    $second = subjectInvitationToken($subject, $realm);
    app(Invitations::class)->accept($first, 'mila', 'correct horse battery');

    expect(fn () => app(Invitations::class)->accept($second, 'intruder', 'another long password'))
        ->toThrow(InvitationUnavailable::class);

    $subject->refresh();
    expect($subject->username)->toBe('mila')
        ->and(Hash::check('correct horse battery', $subject->password))->toBeTrue()
        ->and(Invitation::whereNull('accepted_at')->count())->toBe(1);
});

it('refuses a subject invitation once the member was removed from the realm and gives no credentials', function () {
    $realm = Realm::factory()->create();
    $subject = subjectOnlyMember($realm);
    $token = subjectInvitationToken($subject, $realm);
    app(MemberAdministration::class)->remove(User::factory()->globalAdmin()->create(), $subject, $realm);

    expect(fn () => app(Invitations::class)->accept($token, 'mila', 'correct horse battery'))
        ->toThrow(InvitationUnavailable::class);

    $subject->refresh();
    expect($subject->username)->toBeNull()
        ->and($subject->password)->toBeNull()
        ->and(RealmMembership::where('user_id', $subject->id)->exists())->toBeFalse()
        ->and(Invitation::sole()->accepted_at)->toBeNull();
});

it('turns a username taken while giving a subject credentials into a validation error and leaves the invitation usable', function () {
    $realm = Realm::factory()->create();
    $subject = subjectOnlyMember($realm);
    $token = subjectInvitationToken($subject, $realm);
    User::updating(function (User $user): void {
        if ($user->username === 'mila' && ! User::where('username', 'mila')->exists()) {
            User::factory()->create(['username' => 'mila']);
        }
    });

    expect(fn () => app(Invitations::class)->accept($token, 'mila', 'correct horse battery'))
        ->toThrow(ValidationException::class);

    $subject->refresh();
    expect($subject->username)->toBeNull()
        ->and($subject->password)->toBeNull()
        ->and(RealmMembership::where('user_id', $subject->id)->sole()->role)->toBe(RealmRole::ReaderOwn)
        ->and(Invitation::sole()->isUsable())->toBeTrue();
});

it('keeps the role the subject has when accepting, even when it changed after the invitation was issued', function () {
    $realm = Realm::factory()->create();
    $subject = subjectOnlyMember($realm);
    app(MembershipManager::class)->changeRole($subject, $realm, RealmRole::RealmAdmin);
    $token = subjectInvitationToken($subject, $realm);
    app(MembershipManager::class)->changeRole($subject, $realm, RealmRole::ReaderOwn);

    app(Invitations::class)->accept($token, 'mila', 'correct horse battery');

    $event = MembershipEvent::sole();
    expect(RealmMembership::where('user_id', $subject->id)->sole()->role)->toBe(RealmRole::ReaderOwn)
        ->and($event->old_role)->toBe(RealmRole::ReaderOwn)
        ->and($event->new_role)->toBe(RealmRole::ReaderOwn);
});
