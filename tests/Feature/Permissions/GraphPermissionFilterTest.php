<?php

use App\Graph\EdgeWrite;
use App\Graph\GraphWrite;
use App\Graph\GraphWriter;
use App\Graph\Neo4jConnection;
use App\Graph\NodeWrite;
use App\Graph\Provenance;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Permissions\PermissionFilter;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

/**
 * Write a `Person LIKES Artist` fact sourced from each note, with node ids derived from the note id.
 */
function writeLikesFor(Note ...$notes): void
{
    foreach ($notes as $note) {
        app(GraphWriter::class)->write(new GraphWrite(
            realmId: $note->realm_id,
            provenance: new Provenance(authorId: $note->author_id, visibility: $note->visibility, sourceNoteId: $note->id),
            nodes: [
                new NodeWrite('Person', "person-{$note->id}", ['name' => "Person of {$note->id}"]),
                new NodeWrite('Artist', "artist-{$note->id}", ['name' => "Artist of {$note->id}"]),
            ],
            edges: [new EdgeWrite('LIKES', "person-{$note->id}", "artist-{$note->id}")],
        ));
    }
}

/**
 * Run a read query on the test graph and return one column, sorted.
 *
 * @param array<string, mixed> $parameters
 * @return list<mixed>
 */
function graphColumn(string $cypher, array $parameters, string $column): array
{
    $rows = app(Neo4jConnection::class)->client()->run($cypher, $parameters);

    return collect($rows)->map(fn ($row) => $row->get($column))->sort()->values()->all();
}

it('lets exactly the edges through whose source note the role may see', function (?RealmRole $role, bool $globalAdmin, array $expected) {
    $scene = roleMatrixScene($role, $globalAdmin);
    writeLikesFor(...array_values($scene['notes']));
    $condition = app(PermissionFilter::class)->cypher($scene['user'], $scene['realm'], 'r');

    $sources = graphColumn(
        "MATCH ()-[r:LIKES]->() WHERE {$condition->where} RETURN r.source_note_id AS id",
        $condition->parameters,
        'id',
    );

    expect(roleMatrixKinds($scene['notes'], $sources))->toBe(collect($expected)->sort()->values()->all());
})->with('role matrix');

/**
 * A realm with an author, another member, a realm admin and a global admin; a private note of the author, a shared
 * note of the realm admin, and a shared note of the author in a second realm, each with its own LIKES fact.
 *
 * @return array{realm: Realm, users: array<string, User>, notes: array<string, Note>}
 */
function visibleNodeScene(): array
{
    $realm = Realm::factory()->create();
    $elsewhere = Realm::factory()->create();
    $users = [
        'author' => User::factory()->create(),
        'other member' => User::factory()->create(),
        'realm admin' => User::factory()->create(),
        'global admin' => User::factory()->create(['is_global_admin' => true]),
    ];
    app(MembershipManager::class)->add($users['author'], $realm, RealmRole::Contributor);
    app(MembershipManager::class)->add($users['author'], $elsewhere, RealmRole::Contributor);
    app(MembershipManager::class)->add($users['other member'], $realm, RealmRole::ReaderAll);
    app(MembershipManager::class)->add($users['realm admin'], $realm, RealmRole::RealmAdmin);

    $notes = [
        'private' => Note::factory()->private()->create(['realm_id' => $realm->id, 'author_id' => $users['author']->id]),
        'shared' => Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $users['realm admin']->id]),
        'other realm' => Note::factory()->create(['realm_id' => $elsewhere->id, 'author_id' => $users['author']->id]),
    ];
    writeLikesFor(...array_values($notes));

    return ['realm' => $realm, 'users' => $users, 'notes' => $notes];
}

it('returns a node only when it is in the realm and one of its edges is visible', function (string $viewer, array $expected) {
    $scene = visibleNodeScene();
    $condition = app(PermissionFilter::class)->visibleNode($scene['users'][$viewer], $scene['realm'], 'n');

    $ids = graphColumn("MATCH (n:Person) WHERE {$condition->where} RETURN n.id AS id", $condition->parameters, 'id');

    expect($ids)->toBe(collect($expected)->map(fn (string $kind) => "person-{$scene['notes'][$kind]->id}")->sort()->values()->all());
})->with([
    'the author of the private note' => ['author', ['private', 'shared']],
    'another member' => ['other member', ['shared']],
    'a realm admin' => ['realm admin', ['private', 'shared']],
    'a global admin without membership' => ['global admin', ['private', 'shared']],
]);

it('keeps a node visible to other members when a shared edge also reaches it', function () {
    $scene = visibleNodeScene();
    $private = $scene['notes']['private'];
    $shared = $scene['notes']['shared'];
    app(GraphWriter::class)->write(new GraphWrite(
        realmId: $shared->realm_id,
        provenance: new Provenance(authorId: $shared->author_id, visibility: $shared->visibility, sourceNoteId: $shared->id),
        edges: [new EdgeWrite('LIKES', "person-{$shared->id}", "artist-{$private->id}")],
    ));
    $condition = app(PermissionFilter::class)->visibleNode($scene['users']['other member'], $scene['realm'], 'n');

    $ids = graphColumn("MATCH (n:Artist) WHERE {$condition->where} RETURN n.id AS id", $condition->parameters, 'id');

    expect($ids)->toBe(collect(["artist-{$private->id}", "artist-{$shared->id}"])->sort()->values()->all());
});

it('returns no node to a non-member', function () {
    $scene = visibleNodeScene();
    $condition = app(PermissionFilter::class)->visibleNode(User::factory()->create(), $scene['realm'], 'n');

    expect(graphColumn("MATCH (n) WHERE {$condition->where} RETURN n.id AS id", $condition->parameters, 'id'))->toBe([]);
});

it('refuses a node alias that is not a plain identifier', function () {
    $scene = visibleNodeScene();

    app(PermissionFilter::class)->visibleNode($scene['users']['author'], $scene['realm'], 'n) OR (true');
})->throws(InvalidArgumentException::class);

/**
 * Write `person LIKES artist` sourced from the note, creating either node when it does not exist yet.
 */
function writeLike(Note $note, string $person, string $artist): void
{
    app(GraphWriter::class)->write(new GraphWrite(
        realmId: $note->realm_id,
        provenance: new Provenance(authorId: $note->author_id, visibility: $note->visibility, sourceNoteId: $note->id),
        nodes: [new NodeWrite('Person', $person, ['name' => $person]), new NodeWrite('Artist', $artist, ['name' => $artist])],
        edges: [new EdgeWrite('LIKES', $person, $artist)],
    ));
}

it('returns no two-hop path through an invisible edge and nothing from another realm', function (string $viewer, array $expected) {
    $realm = Realm::factory()->create();
    $elsewhere = Realm::factory()->create();
    $author = User::factory()->create();
    $reader = User::factory()->create();
    app(MembershipManager::class)->add($author, $realm, RealmRole::Contributor);
    app(MembershipManager::class)->add($reader, $realm, RealmRole::ReaderAll);
    app(MembershipManager::class)->add($reader, $elsewhere, RealmRole::Contributor);
    $shared = Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $author->id]);
    $private = Note::factory()->private()->create(['realm_id' => $realm->id, 'author_id' => $author->id]);
    $abroad = Note::factory()->create(['realm_id' => $elsewhere->id, 'author_id' => $reader->id]);
    writeLike($shared, 'anna', 'miles');
    writeLike($shared, 'dirk', 'miles');
    writeLike($private, 'carl', 'miles');
    writeLike($abroad, 'xena', 'coltrane');
    writeLike($abroad, 'yves', 'coltrane');
    $user = ['author' => $author, 'reader' => $reader][$viewer];
    $filter = app(PermissionFilter::class);
    $conditions = [
        $filter->cypher($user, $realm, 'r1'),
        $filter->cypher($user, $realm, 'r2'),
        $filter->visibleNode($user, $realm, 'a'),
        $filter->visibleNode($user, $realm, 'b'),
        $filter->visibleNode($user, $realm, 'c'),
    ];
    $where = collect($conditions)->map(fn ($condition) => $condition->where)->implode(' AND ');
    $parameters = array_merge(...array_map(fn ($condition) => $condition->parameters, $conditions));

    $paths = graphColumn(
        "MATCH (a:Person)-[r1:LIKES]->(b:Artist)<-[r2:LIKES]-(c:Person) WHERE {$where} RETURN a.id + '>' + c.id AS path",
        $parameters,
        'path',
    );

    expect($paths)->toBe(collect($expected)->sort()->values()->all());
})->with([
    'the author of the private note' => ['author', ['anna>carl', 'anna>dirk', 'carl>anna', 'carl>dirk', 'dirk>anna', 'dirk>carl']],
    'a reader of the realm who is a member of the other realm' => ['reader', ['anna>dirk', 'dirk>anna']],
]);
