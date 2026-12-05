<?php

use App\Graph\ManualEntry;
use App\Models\MembershipEvent;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Realms\MemberAdministration;
use App\Realms\MembershipAction;
use App\Realms\MembershipManager;
use App\Realms\PersonLinks;
use App\Realms\RealmRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

/**
 * A realm with a realm admin and a contributor member.
 *
 * @return array{0: Realm, 1: User, 2: User}
 */
function linkFixture(): array
{
    $realm = Realm::factory()->create();
    $admin = User::factory()->create();
    $member = User::factory()->create();
    app(MembershipManager::class)->add($admin, $realm, RealmRole::RealmAdmin);
    app(MembershipManager::class)->add($member, $realm, RealmRole::Contributor);

    return [$realm, $admin, $member];
}

/**
 * The membership of the user in the realm.
 */
function membershipOf(User $user, Realm $realm): RealmMembership
{
    return RealmMembership::where('user_id', $user->id)->where('realm_id', $realm->id)->firstOrFail();
}

/**
 * Add a person to the realm's graph and return the node id.
 */
function linkPersonNode(User $by, Realm $realm, string $name): string
{
    return app(ManualEntry::class)->addPerson($by, $realm, $name)->payload['nodes'][0]['id'];
}

/**
 * The person node the user's membership points at.
 */
function storedLink(User $user, Realm $realm): ?string
{
    return RealmMembership::where('user_id', $user->id)->where('realm_id', $realm->id)->value('person_node_id');
}

it('lets a realm admin link, relink and unlink a member and logs each change', function () {
    [$realm, $admin, $member] = linkFixture();
    $first = linkPersonNode($admin, $realm, 'Bas');
    $second = linkPersonNode($admin, $realm, 'Bas de Kort');
    $service = app(MemberAdministration::class);

    $service->linkPerson($admin, membershipOf($member, $realm), $first);
    $service->linkPerson($admin, membershipOf($member, $realm), $second);
    $service->linkPerson($admin, membershipOf($member, $realm), null);

    expect(storedLink($member, $realm))->toBeNull();
    $events = MembershipEvent::orderBy('id')->get();
    expect($events)->toHaveCount(3)
        ->and($events[0]->action)->toBe(MembershipAction::PersonLinked)
        ->and($events[0]->old_person_node_id)->toBeNull()
        ->and($events[0]->new_person_node_id)->toBe($first)
        ->and($events[1]->action)->toBe(MembershipAction::PersonLinked)
        ->and($events[1]->old_person_node_id)->toBe($first)
        ->and($events[1]->new_person_node_id)->toBe($second)
        ->and($events[2]->action)->toBe(MembershipAction::PersonUnlinked)
        ->and($events[2]->old_person_node_id)->toBe($second)
        ->and($events[2]->new_person_node_id)->toBeNull()
        ->and($events[2]->actor_id)->toBe($admin->id)
        ->and($events[2]->subject_id)->toBe($member->id);
});

it('logs nothing when the link does not change', function () {
    [$realm, $admin, $member] = linkFixture();
    $node = linkPersonNode($admin, $realm, 'Bas');
    $service = app(MemberAdministration::class);

    $service->linkPerson($admin, membershipOf($member, $realm), $node);
    $service->linkPerson($admin, membershipOf($member, $realm), $node);
    $service->linkPerson($admin, membershipOf($member, $realm), null);
    $service->linkPerson($admin, membershipOf($member, $realm), null);

    expect(MembershipEvent::count())->toBe(2);
});

it('lets a global admin link a member of a realm they do not belong to', function () {
    [$realm, $admin, $member] = linkFixture();
    $node = linkPersonNode($admin, $realm, 'Bas');
    $global = User::factory()->globalAdmin()->create();

    app(MemberAdministration::class)->linkPerson($global, membershipOf($member, $realm), $node);

    expect(storedLink($member, $realm))->toBe($node);
});

it('refuses members linking themselves or others and realm admins linking themselves', function () {
    [$realm, $admin, $member] = linkFixture();
    $node = linkPersonNode($admin, $realm, 'Bas');
    $service = app(MemberAdministration::class);

    expect(fn () => $service->linkPerson($member, membershipOf($member, $realm), $node))->toThrow(AuthorizationException::class)
        ->and(fn () => $service->linkPerson($admin, membershipOf($admin, $realm), $node))->toThrow(AuthorizationException::class)
        ->and(storedLink($member, $realm))->toBeNull()
        ->and(MembershipEvent::count())->toBe(0);
});

it('refuses a node that is not a visible person of the realm', function () {
    [$realm, $admin, $member] = linkFixture();
    $otherRealm = Realm::factory()->create();
    $otherAdmin = User::factory()->create();
    app(MembershipManager::class)->add($otherAdmin, $otherRealm, RealmRole::RealmAdmin);
    $foreign = linkPersonNode($otherAdmin, $otherRealm, 'Stranger');
    $service = app(MemberAdministration::class);

    expect(fn () => $service->linkPerson($admin, membershipOf($member, $realm), $foreign))->toThrow(ValidationException::class)
        ->and(fn () => $service->linkPerson($admin, membershipOf($member, $realm), 'missing'))->toThrow(ValidationException::class)
        ->and(storedLink($member, $realm))->toBeNull();
});

it('refuses a node that is already linked to another member', function () {
    [$realm, $admin, $member] = linkFixture();
    $other = User::factory()->create();
    app(MembershipManager::class)->add($other, $realm, RealmRole::Contributor);
    $node = linkPersonNode($admin, $realm, 'Bas');
    $service = app(MemberAdministration::class);
    $service->linkPerson($admin, membershipOf($other, $realm), $node);

    expect(fn () => $service->linkPerson($admin, membershipOf($member, $realm), $node))->toThrow(ValidationException::class)
        ->and(storedLink($member, $realm))->toBeNull()
        ->and(MembershipEvent::count())->toBe(1);
});

it('creates a person named after the member and links it', function () {
    [$realm, $admin, $member] = linkFixture();

    $service = app(MemberAdministration::class);
    $service->createAndLinkPerson($admin, membershipOf($member, $realm));

    $node = storedLink($member, $realm);
    $rows = test()->graph()->run('MATCH (p:Person {id: $id, realm_id: $realm}) RETURN p.name AS name', ['id' => $node, 'realm' => $realm->id]);
    expect($rows->first()->get('name'))->toBe($member->name)
        ->and(MembershipEvent::sole()->new_person_node_id)->toBe($node);
});

it('creates a new person for an already linked member, keeps the old node and logs one relink', function () {
    [$realm, $admin, $member] = linkFixture();
    $old = linkPersonNode($admin, $realm, 'Bas');
    $service = app(MemberAdministration::class);
    $service->linkPerson($admin, membershipOf($member, $realm), $old);

    $service->createAndLinkPerson($admin, membershipOf($member, $realm));

    $new = storedLink($member, $realm);
    $events = MembershipEvent::where('action', MembershipAction::PersonLinked)->orderBy('id')->get();
    $count = fn (string $id) => test()->graph()->run('MATCH (p:Person {id: $id, realm_id: $realm}) RETURN count(p) AS n', ['id' => $id, 'realm' => $realm->id])->first()->get('n');
    expect($new)->not->toBe($old)
        ->and($count($old))->toBe(1)
        ->and($count($new))->toBe(1)
        ->and($events)->toHaveCount(2)
        ->and($events[1]->old_person_node_id)->toBe($old)
        ->and($events[1]->new_person_node_id)->toBe($new);
});

it('looks the link up in both directions and keeps the node when the membership is removed', function () {
    [$realm, $admin, $member] = linkFixture();
    $node = linkPersonNode($admin, $realm, 'Bas');
    $service = app(MemberAdministration::class);
    $service->linkPerson($admin, membershipOf($member, $realm), $node);
    $links = app(PersonLinks::class);

    expect($links->personOf($member, $realm))->toBe($node)
        ->and($links->personOf($admin, $realm))->toBeNull()
        ->and($links->memberOf($realm, $node)?->is($member))->toBeTrue()
        ->and($links->memberOf($realm, 'other'))->toBeNull();

    $service->remove($admin, $member, $realm);

    expect($links->personOf($member, $realm))->toBeNull()
        ->and($links->memberOf($realm, $node))->toBeNull();
    $rows = test()->graph()->run('MATCH (p:Person {id: $id}) RETURN count(p) AS n', ['id' => $node]);
    expect($rows->first()->get('n'))->toBe(1);
});
