<?php

use App\Models\MembershipEvent;
use App\Models\Note;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\MemberAdministration;
use App\Realms\MembershipAction;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use App\Security\PasswordVerifier;
use Illuminate\Auth\Access\AuthorizationException;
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

it('logs nothing when the new role equals the current role', function () {
    $realm = Realm::factory()->create();
    $realmAdmin = memberWithRole($realm, RealmRole::RealmAdmin);
    $member = memberWithRole($realm, RealmRole::Contributor);

    app(MemberAdministration::class)->changeRole($realmAdmin, $member, $realm, RealmRole::Contributor);

    expect(storedRole($member, $realm))->toBe(RealmRole::Contributor);
    expect(MembershipEvent::count())->toBe(0);
});

dataset('refused member changes', [
    'a contributor' => [fn (Realm $realm) => [memberWithRole($realm, RealmRole::Contributor), memberWithRole($realm, RealmRole::ReaderAll)]],
    'a reader of all notes' => [fn (Realm $realm) => [memberWithRole($realm, RealmRole::ReaderAll), memberWithRole($realm, RealmRole::ReaderOwn)]],
    'a reader of own notes' => [fn (Realm $realm) => [memberWithRole($realm, RealmRole::ReaderOwn), memberWithRole($realm, RealmRole::ReaderAll)]],
    'a non-member' => [fn (Realm $realm) => [User::factory()->create(), memberWithRole($realm, RealmRole::ReaderAll)]],
    'a realm admin of another realm' => [fn (Realm $realm) => [memberWithRole(Realm::factory()->create(), RealmRole::RealmAdmin), memberWithRole($realm, RealmRole::ReaderAll)]],
    'a realm admin acting on themselves' => [function (Realm $realm) {
        $realmAdmin = memberWithRole($realm, RealmRole::RealmAdmin);

        return [$realmAdmin, $realmAdmin];
    }],
    'a realm admin acting on a global admin' => [function (Realm $realm) {
        $globalAdmin = User::factory()->globalAdmin()->create();
        app(MembershipManager::class)->add($globalAdmin, $realm, RealmRole::ReaderAll);

        return [memberWithRole($realm, RealmRole::RealmAdmin), $globalAdmin];
    }],
]);

it('refuses a role change by an actor who may not make it, changing and logging nothing', function (Closure $scene) {
    $realm = Realm::factory()->create();
    [$actor, $member] = $scene($realm);
    $before = storedRole($member, $realm);

    expect(fn () => app(MemberAdministration::class)->changeRole($actor, $member, $realm, RealmRole::Contributor))
        ->toThrow(AuthorizationException::class);

    expect(storedRole($member, $realm))->toBe($before);
    expect(MembershipEvent::count())->toBe(0);
})->with('refused member changes');

it('removes a member, logs it and keeps their notes in the realm', function () {
    $realm = Realm::factory()->create();
    $realmAdmin = memberWithRole($realm, RealmRole::RealmAdmin);
    $member = memberWithRole($realm, RealmRole::Contributor);
    $notes = Note::factory()->count(2)->sequence([], ['visibility' => NoteVisibility::Private])
        ->create(['realm_id' => $realm->id, 'author_id' => $member->id]);

    app(MemberAdministration::class)->remove($realmAdmin, $member, $realm);

    expect(storedRole($member, $realm))->toBeNull();
    expect(Note::whereKey($notes->modelKeys())->count())->toBe(2);
    $event = MembershipEvent::sole();
    expect($event->action)->toBe(MembershipAction::Removed)
        ->and($event->realm_id)->toBe($realm->id)
        ->and($event->actor_id)->toBe($realmAdmin->id)
        ->and($event->subject_id)->toBe($member->id)
        ->and($event->old_role)->toBe(RealmRole::Contributor)
        ->and($event->new_role)->toBeNull();
});

it('lets a global admin remove themselves', function () {
    $realm = Realm::factory()->create();
    $admin = User::factory()->globalAdmin()->create();
    app(MembershipManager::class)->add($admin, $realm, RealmRole::RealmAdmin);

    app(MemberAdministration::class)->remove($admin, $admin, $realm);

    expect(storedRole($admin, $realm))->toBeNull();
});

it('refuses a removal by an actor who may not make it, changing and logging nothing', function (Closure $scene) {
    $realm = Realm::factory()->create();
    [$actor, $member] = $scene($realm);
    $before = storedRole($member, $realm);

    expect(fn () => app(MemberAdministration::class)->remove($actor, $member, $realm))
        ->toThrow(AuthorizationException::class);

    expect(storedRole($member, $realm))->toBe($before);
    expect(MembershipEvent::count())->toBe(0);
})->with('refused member changes');

it('adds a subject-only member with a name, no credentials and a reader_own membership, and logs it', function () {
    $realm = Realm::factory()->create();
    $realmAdmin = memberWithRole($realm, RealmRole::RealmAdmin);

    $subject = app(MemberAdministration::class)->addSubject($realmAdmin, $realm, 'Grandma Rose', 'grandmother');

    $stored = User::find($subject->id);
    expect($stored->name)->toBe('Grandma Rose')
        ->and($stored->username)->toBeNull()
        ->and($stored->password)->toBeNull()
        ->and($stored->is_global_admin)->toBeFalse();
    $membership = RealmMembership::where('user_id', $subject->id)->sole();
    expect($membership->realm_id)->toBe($realm->id)
        ->and($membership->role)->toBe(RealmRole::ReaderOwn)
        ->and($membership->relation)->toBe('grandmother');
    $event = MembershipEvent::sole();
    expect($event->action)->toBe(MembershipAction::SubjectAdded)
        ->and($event->actor_id)->toBe($realmAdmin->id)
        ->and($event->subject_id)->toBe($subject->id)
        ->and($event->old_role)->toBeNull()
        ->and($event->new_role)->toBe(RealmRole::ReaderOwn);
});

it('lets a global admin add a subject-only member to a realm they are not a member of', function () {
    $realm = Realm::factory()->create();

    $subject = app(MemberAdministration::class)->addSubject(User::factory()->globalAdmin()->create(), $realm, 'Sam', null);

    expect(storedRole($subject, $realm))->toBe(RealmRole::ReaderOwn);
});

it('never lets a subject-only member sign in', function () {
    $realm = Realm::factory()->create();
    $subject = app(MemberAdministration::class)->addSubject(User::factory()->globalAdmin()->create(), $realm, 'Grandma Rose', null);

    expect(app(PasswordVerifier::class)->verify('Grandma Rose', ''))->toBeNull();
    $this->post('/login', ['username' => 'Grandma Rose', 'password' => 'password']);
    $this->assertGuest();
    expect(auth()->id())->not->toBe($subject->id);
});

dataset('actors who may not add members', [
    'a contributor' => [fn (Realm $realm) => memberWithRole($realm, RealmRole::Contributor)],
    'a reader of all notes' => [fn (Realm $realm) => memberWithRole($realm, RealmRole::ReaderAll)],
    'a reader of own notes' => [fn (Realm $realm) => memberWithRole($realm, RealmRole::ReaderOwn)],
    'a non-member' => [fn (Realm $realm) => User::factory()->create()],
    'a realm admin of another realm' => [fn (Realm $realm) => memberWithRole(Realm::factory()->create(), RealmRole::RealmAdmin)],
]);

it('refuses adding a subject-only member by an actor who may not manage members, creating and logging nothing', function (Closure $actorIn) {
    $realm = Realm::factory()->create();
    $actor = $actorIn($realm);
    $users = User::count();

    expect(fn () => app(MemberAdministration::class)->addSubject($actor, $realm, 'Grandma Rose', null))
        ->toThrow(AuthorizationException::class);

    expect(User::count())->toBe($users);
    expect(MembershipEvent::count())->toBe(0);
})->with('actors who may not add members');

it('answers mayChange for every actor and member pairing', function (string $actorKind, string $memberKind, bool $expected) {
    $realm = Realm::factory()->create();
    $realmAdmin = memberWithRole($realm, RealmRole::RealmAdmin);
    $globalAdmin = User::factory()->create(['is_global_admin' => true]);
    $contributor = memberWithRole($realm, RealmRole::Contributor);
    $other = memberWithRole($realm, RealmRole::ReaderAll);
    $people = [
        'realm admin' => $realmAdmin,
        'global admin' => $globalAdmin,
        'contributor' => $contributor,
        'other member' => $other,
    ];

    expect(app(MemberAdministration::class)->mayChange($people[$actorKind], $people[$memberKind], $realm))->toBe($expected);
})->with([
    'realm admin on another member' => ['realm admin', 'other member', true],
    'realm admin on themselves' => ['realm admin', 'realm admin', false],
    'realm admin on a global admin' => ['realm admin', 'global admin', false],
    'global admin on a member' => ['global admin', 'other member', true],
    'global admin on themselves' => ['global admin', 'global admin', true],
    'contributor on another member' => ['contributor', 'other member', false],
]);
