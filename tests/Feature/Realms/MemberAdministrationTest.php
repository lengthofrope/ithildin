<?php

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
 * A new user with the given role in the realm.
 */
function memberWithRole(Realm $realm, RealmRole $role): User
{
    $user = User::factory()->create();
    app(MembershipManager::class)->add($user, $realm, $role);

    return $user;
}

/**
 * The role the user holds in the realm, read from the database.
 */
function storedRole(User $user, Realm $realm): ?RealmRole
{
    return RealmMembership::where('user_id', $user->id)->where('realm_id', $realm->id)->first()?->role;
}

it('lets a global admin change a role in a realm they are not a member of and logs it', function () {
    $realm = Realm::factory()->create();
    $admin = User::factory()->globalAdmin()->create();
    $member = memberWithRole($realm, RealmRole::ReaderAll);

    app(MemberAdministration::class)->changeRole($admin, $member, $realm, RealmRole::Contributor);

    expect(storedRole($member, $realm))->toBe(RealmRole::Contributor);
    $event = MembershipEvent::sole();
    expect($event->action)->toBe(MembershipAction::RoleChanged)
        ->and($event->realm_id)->toBe($realm->id)
        ->and($event->actor_id)->toBe($admin->id)
        ->and($event->subject_id)->toBe($member->id)
        ->and($event->old_role)->toBe(RealmRole::ReaderAll)
        ->and($event->new_role)->toBe(RealmRole::Contributor);
});

it('lets a realm admin grant realm admin in their own realm and logs it', function () {
    $realm = Realm::factory()->create();
    $realmAdmin = memberWithRole($realm, RealmRole::RealmAdmin);
    $member = memberWithRole($realm, RealmRole::Contributor);

    app(MemberAdministration::class)->changeRole($realmAdmin, $member, $realm, RealmRole::RealmAdmin);

    expect(storedRole($member, $realm))->toBe(RealmRole::RealmAdmin);
    $event = MembershipEvent::sole();
    expect($event->actor_id)->toBe($realmAdmin->id)
        ->and($event->old_role)->toBe(RealmRole::Contributor)
        ->and($event->new_role)->toBe(RealmRole::RealmAdmin);
});

it('lets a global admin change their own role', function () {
    $realm = Realm::factory()->create();
    $admin = User::factory()->globalAdmin()->create();
    app(MembershipManager::class)->add($admin, $realm, RealmRole::RealmAdmin);

    app(MemberAdministration::class)->changeRole($admin, $admin, $realm, RealmRole::ReaderAll);

    expect(storedRole($admin, $realm))->toBe(RealmRole::ReaderAll);
});
