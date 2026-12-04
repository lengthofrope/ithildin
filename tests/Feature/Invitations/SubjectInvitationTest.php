<?php

use App\Invitations\Invitations;
use App\Models\Invitation;
use App\Models\MembershipEvent;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Realms\MemberAdministration;
use App\Realms\MembershipAction;
use App\Realms\RealmRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;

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

    $token = app(Invitations::class)->createForSubject($admin, $subject, $realm, RealmRole::Contributor);

    $invitation = Invitation::sole();
    $event = MembershipEvent::sole();
    expect($invitation->token_hash)->toBe(hash('sha256', $token))
        ->and($invitation->realm_id)->toBe($realm->id)
        ->and($invitation->subject_id)->toBe($subject->id)
        ->and($invitation->role)->toBe(RealmRole::Contributor)
        ->and($invitation->name)->toBe('Mila')
        ->and($invitation->relation)->toBe('daughter')
        ->and($invitation->inviter_id)->toBe($admin->id)
        ->and($event->action)->toBe(MembershipAction::Invited)
        ->and($event->subject_id)->toBe($subject->id)
        ->and($event->invitation_id)->toBe($invitation->id)
        ->and($event->new_role)->toBe(RealmRole::Contributor);
});

it('refuses to invite a user who already signs in or is not a member of the realm as a subject, and stores nothing', function (Closure $makeUser) {
    $realm = Realm::factory()->create();
    $user = $makeUser($realm);
    MembershipEvent::query()->delete();

    expect(fn () => app(Invitations::class)->createForSubject(User::factory()->globalAdmin()->create(), $user, $realm, RealmRole::Contributor))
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
