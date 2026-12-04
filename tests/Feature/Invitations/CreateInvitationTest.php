<?php

use App\Invitations\Invitations;
use App\Models\Invitation;
use App\Models\MembershipEvent;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Realms\MembershipAction;
use App\Realms\RealmRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * A new user holding the given role in the realm.
 */
function inviterWithRole(Realm $realm, RealmRole $role): User
{
    $user = User::factory()->create();
    RealmMembership::factory()->for($user)->for($realm)->create(['role' => $role]);

    return $user;
}

it('lets a global admin invite to a realm they are not a member of and stores only the token hash', function () {
    $this->freezeSecond();
    $realm = Realm::factory()->create();
    $admin = User::factory()->globalAdmin()->create();

    $token = app(Invitations::class)->create($admin, $realm, RealmRole::Contributor, 'Sam', 'brother');

    $invitation = Invitation::sole();
    expect($token)->toHaveLength(40)
        ->and($invitation->token_hash)->toBe(hash('sha256', $token))
        ->and(in_array($token, $invitation->getAttributes(), true))->toBeFalse()
        ->and($invitation->realm_id)->toBe($realm->id)
        ->and($invitation->role)->toBe(RealmRole::Contributor)
        ->and($invitation->name)->toBe('Sam')
        ->and($invitation->relation)->toBe('brother')
        ->and($invitation->subject_id)->toBeNull()
        ->and($invitation->inviter_id)->toBe($admin->id)
        ->and($invitation->expires_at->equalTo(now()->addDays(7)))->toBeTrue()
        ->and($invitation->accepted_at)->toBeNull()
        ->and($invitation->revoked_at)->toBeNull();
});

it('logs the invitation without a subject user', function () {
    $realm = Realm::factory()->create();
    $admin = User::factory()->globalAdmin()->create();

    app(Invitations::class)->create($admin, $realm, RealmRole::RealmAdmin, 'Sam', null);

    $event = MembershipEvent::sole();
    expect($event->action)->toBe(MembershipAction::Invited)
        ->and($event->realm_id)->toBe($realm->id)
        ->and($event->actor_id)->toBe($admin->id)
        ->and($event->subject_id)->toBeNull()
        ->and($event->invitation_id)->toBe(Invitation::sole()->id)
        ->and($event->old_role)->toBeNull()
        ->and($event->new_role)->toBe(RealmRole::RealmAdmin);
});

it('lets a realm admin invite to their own realm', function () {
    $realm = Realm::factory()->create();
    $realmAdmin = inviterWithRole($realm, RealmRole::RealmAdmin);

    $token = app(Invitations::class)->create($realmAdmin, $realm, RealmRole::ReaderAll, 'Sam', null);

    expect(Invitation::sole()->token_hash)->toBe(hash('sha256', $token))
        ->and(Invitation::sole()->inviter_id)->toBe($realmAdmin->id);
});

it('gives every invitation its own token', function () {
    $realm = Realm::factory()->create();
    $admin = User::factory()->globalAdmin()->create();

    $first = app(Invitations::class)->create($admin, $realm, RealmRole::Contributor, 'Sam', null);
    $second = app(Invitations::class)->create($admin, $realm, RealmRole::Contributor, 'Sam', null);

    expect($first)->not->toBe($second);
});

it('refuses any other actor and stores nothing', function (?RealmRole $role) {
    $realm = Realm::factory()->create();
    $actor = User::factory()->create();
    RealmMembership::factory()->for($actor)->for(Realm::factory())->create(['role' => RealmRole::RealmAdmin]);
    if ($role !== null) {
        RealmMembership::factory()->for($actor)->for($realm)->create(['role' => $role]);
    }

    expect(fn () => app(Invitations::class)->create($actor, $realm, RealmRole::ReaderOwn, 'Sam', null))
        ->toThrow(AuthorizationException::class);
    expect(Invitation::count())->toBe(0)
        ->and(MembershipEvent::count())->toBe(0);
})->with([
    'contributor' => [RealmRole::Contributor],
    'reader_all' => [RealmRole::ReaderAll],
    'reader_own' => [RealmRole::ReaderOwn],
    'realm admin of another realm only' => [null],
]);

it('stores no invitation when its event cannot be written', function () {
    $realm = Realm::factory()->create();
    $admin = User::factory()->globalAdmin()->create();
    MembershipEvent::creating(fn () => throw new RuntimeException('log unavailable'));

    expect(fn () => app(Invitations::class)->create($admin, $realm, RealmRole::Contributor, 'Sam', null))
        ->toThrow(RuntimeException::class, 'log unavailable');
    expect(Invitation::count())->toBe(0);
});
