<?php

use App\Graph\ManualEntry;
use App\Graph\Neo4jConnection;
use App\Graph\PeopleDirectory;
use App\Graph\PersonFacts;
use App\Models\Realm;
use App\Models\SameAsProposal;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Permissions\PermissionFilter;
use App\Permissions\Validity;
use App\RealmLinks\RealmLinker;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

/**
 * The ids of the people the user sees in the realm's people directory, sorted.
 *
 * @return list<string>
 */
function directoryIds(User $user, Realm $realm): array
{
    $ids = array_column(app(PeopleDirectory::class)->people($user, $realm), 'id');
    sort($ids);

    return $ids;
}

/**
 * How many SAME_AS edges pass the generic edge condition for the user in the realm.
 */
function passingSameAs(User $user, Realm $realm): int
{
    $edge = app(PermissionFilter::class)->cypher($user, $realm, 'r');

    return app(Neo4jConnection::class)->client()->run("MATCH ()-[r:SAME_AS]->() WHERE {$edge->where} RETURN count(r) AS c", $edge->parameters)->first()->get('c');
}

/**
 * Whether the node passes the generic node condition for the user in the realm.
 */
function nodeVisible(User $user, Realm $realm, string $nodeId): bool
{
    $node = app(PermissionFilter::class)->visibleNode($user, $realm, 'n');

    return app(Neo4jConnection::class)->client()->run("MATCH (n {id: \$id}) WHERE {$node->where} RETURN count(n) AS c", ['id' => $nodeId, ...$node->parameters])->first()->get('c') > 0;
}

beforeEach(function () {
    $this->admin = User::factory()->create(['is_global_admin' => true]);
    $this->a = Realm::factory()->create();
    $this->b = Realm::factory()->create();
    $entry = app(ManualEntry::class);
    $entry->addFact($this->admin, $this->a, ['label' => 'Person', 'name' => 'Bas'], 'LIVES_IN', ['label' => 'Place', 'name' => 'Utrecht']);
    $entry->addPerson($this->admin, $this->a, 'Twin', visibility: NoteVisibility::Private);
    $entry->addFact($this->admin, $this->b, ['label' => 'Person', 'name' => 'Bas'], 'LIKES', ['label' => 'Genre', 'name' => 'Trip-hop']);
    $entry->addPerson($this->admin, $this->b, 'Twin');
    $this->twinA = $this->graph()->run('MATCH (n {realm_id: $r, name: "Twin"}) RETURN n.id AS id', ['r' => $this->a->id])->first()->get('id');
    $this->link = app(RealmLinker::class)->link($this->admin, $this->a, $this->b);
});

/**
 * Approve every proposal of the link.
 */
function approveAll(User $admin): void
{
    foreach (SameAsProposal::all() as $proposal) {
        app(RealmLinker::class)->approve($admin, $proposal);
    }
}

it('lets no SAME_AS change what a member of A only or a global admin sees through the generic filter', function (?RealmRole $role) {
    $user = $this->admin;

    if ($role !== null) {
        $user = User::factory()->create();
        app(MembershipManager::class)->add($user, $this->a, $role);
        $user->refresh();
    }

    $before = [directoryIds($user, $this->a), directoryIds($user, $this->b)];
    approveAll($this->admin);

    expect(SameAsProposal::where('status', SameAsProposal::APPROVED)->count())->toBe(2)
        ->and([directoryIds($user, $this->a), directoryIds($user, $this->b)])->toBe($before)
        ->and(passingSameAs($user, $this->a))->toBe(0)
        ->and(passingSameAs($user, $this->b))->toBe(0);
})->with([
    'reader_own' => RealmRole::ReaderOwn,
    'reader_all' => RealmRole::ReaderAll,
    'contributor' => RealmRole::Contributor,
    'realm admin' => RealmRole::RealmAdmin,
    'global admin' => null,
]);

it('never makes a node of A visible through its SAME_AS alone', function () {
    $reader = User::factory()->create();
    app(MembershipManager::class)->add($reader, $this->a, RealmRole::ReaderAll);
    $reader->refresh();

    approveAll($this->admin);

    expect($this->graph()->run('MATCH ({id: $id})-[r:SAME_AS]->() RETURN count(r) AS c', ['id' => $this->twinA])->first()->get('c'))->toBe(1)
        ->and(nodeVisible($reader, $this->a, $this->twinA))->toBeFalse();
});

it('lets a member of both realms cross only through PersonFacts', function () {
    $member = User::factory()->create();
    app(MembershipManager::class)->add($member, $this->a, RealmRole::Contributor);
    app(MembershipManager::class)->add($member, $this->b, RealmRole::Contributor);
    $member->refresh();
    $basA = $this->graph()->run('MATCH (n {realm_id: $r, name: "Bas"}) RETURN n.id AS id', ['r' => $this->a->id])->first()->get('id');
    $basB = $this->graph()->run('MATCH (n {realm_id: $r, name: "Bas"}) RETURN n.id AS id', ['r' => $this->b->id])->first()->get('id');

    approveAll($this->admin);
    $page = app(PersonFacts::class)->for($member, $this->a, $basA, Validity::now());

    expect(directoryIds($member, $this->a))->not->toContain($basB)
        ->and(directoryIds($member, $this->b))->not->toContain($basA)
        ->and(passingSameAs($member, $this->a))->toBe(0)
        ->and(passingSameAs($member, $this->b))->toBe(0)
        ->and(collect($page['facts'])->pluck('realm_id')->unique()->sort()->values()->all())->toBe([$this->a->id, $this->b->id]);
});
