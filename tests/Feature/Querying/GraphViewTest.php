<?php

use App\Graph\GraphSchema;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Querying\GraphSlice;
use App\Querying\GraphView;
use App\Querying\Tools\GraphTraversal;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

require_once __DIR__.'/../../Fixtures/querying/graph.php';

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(fn () => app(GraphSchema::class)->apply());

/**
 * A realm with an author (contributor) and a viewer of the given role, plus a second realm the viewer also belongs to.
 *
 * @return array{realm: Realm, otherRealm: Realm, author: User, viewer: User}
 */
function graphViewScene(RealmRole $viewerRole = RealmRole::ReaderAll): array
{
    $realm = Realm::factory()->create();
    $otherRealm = Realm::factory()->create();
    $author = User::factory()->create();
    $viewer = User::factory()->create();
    app(MembershipManager::class)->add($author, $realm, RealmRole::Contributor);
    app(MembershipManager::class)->add($viewer, $realm, $viewerRole);
    app(MembershipManager::class)->add($viewer, $otherRealm, RealmRole::RealmAdmin);

    return ['realm' => $realm, 'otherRealm' => $otherRealm, 'author' => $author, 'viewer' => $viewer];
}

/**
 * A note of a user in a realm, shared or private.
 */
function graphViewNote(User $author, Realm $realm, bool $private = false): Note
{
    $factory = Note::factory();

    return ($private ? $factory->private() : $factory)->create(['realm_id' => $realm->id, 'author_id' => $author->id]);
}

/**
 * The node ids of a slice, sorted.
 *
 * @return list<string>
 */
function graphViewNodeIds(GraphSlice $slice): array
{
    $ids = array_column($slice->nodes, 'id');
    sort($ids);

    return $ids;
}

/**
 * The edges of a slice as "from TYPE to", sorted.
 *
 * @return list<string>
 */
function graphViewEdges(GraphSlice $slice): array
{
    $edges = array_map(fn (array $edge) => "{$edge['from']} {$edge['type']} {$edge['to']}", $slice->edges);
    sort($edges);

    return $edges;
}

it('returns the start node, its visible neighbours and the edges between them in the design shapes', function () {
    $scene = graphViewScene();
    $note = graphViewNote($scene['author'], $scene['realm']);
    queryingWrite($note, ['w-film' => ['Work', 'Film'], 'p-bas' => ['Person', 'Bas'], 'a-band' => ['Artist', 'Band']], [
        ['MADE', 'p-bas', 'w-film'],
        ['MADE', 'a-band', 'w-film'],
    ]);
    queryingCypher("MATCH (n {id: 'p-bas'}) SET n.birth_year = 1980");
    queryingCypher("MATCH (n {id: 'w-film'}) SET n.kind = 'film'");

    $slice = app(GraphView::class)->neighbourhood($scene['viewer'], $scene['realm'], 'w-film');

    $array = $slice->toArray();
    $edge = collect($array['edges'])->firstWhere('from', 'a-band');

    expect($array['node'])->toBe(['id' => 'w-film', 'label' => 'Work', 'name' => 'Film', 'details' => ['kind' => 'film']])
        ->and($array['cut'])->toBeFalse()
        ->and($array['nodes'][0])->toBe($array['node'])
        ->and($array['nodes'])->toContain(['id' => 'p-bas', 'label' => 'Person', 'name' => 'Bas', 'details' => ['birth_year' => 1980]])
        ->and($array['nodes'])->toContain(['id' => 'a-band', 'label' => 'Artist', 'name' => 'Band', 'details' => []])
        ->and(graphViewNodeIds($slice))->toBe(['a-band', 'p-bas', 'w-film'])
        ->and(graphViewEdges($slice))->toBe(['a-band MADE w-film', 'p-bas MADE w-film'])
        ->and(array_keys($edge))->toBe(['id', 'type', 'from', 'to', 'origin', 'valid_from', 'valid_to', 'source_note_id'])
        ->and($edge['to'])->toBe('w-film')
        ->and($edge['origin'])->toBe('user')
        ->and($edge['valid_to'])->toBeNull()
        ->and($edge['valid_from'])->not->toBeNull()
        ->and((string) $edge['source_note_id'])->toBe((string) $note->id);
});

it('returns null for an unknown id, a node of another realm and a node the user may not see', function () {
    $scene = graphViewScene();
    queryingWrite(graphViewNote($scene['author'], $scene['realm']), ['p-a' => ['Person', 'Ann'], 'a-x' => ['Artist', 'X']], [['LIKES', 'p-a', 'a-x']]);
    queryingWrite(graphViewNote($scene['author'], $scene['realm'], private: true), ['p-secret' => ['Person', 'Secret']], [['LIKES', 'p-secret', 'a-x']]);
    queryingWrite(graphViewNote($scene['viewer'], $scene['otherRealm']), ['p-foreign' => ['Person', 'Foreign'], 'a-f' => ['Artist', 'F']], [['LIKES', 'p-foreign', 'a-f']]);

    $view = app(GraphView::class);

    expect($view->neighbourhood($scene['viewer'], $scene['realm'], 'p-unknown'))->toBeNull()
        ->and($view->neighbourhood($scene['viewer'], $scene['realm'], 'p-foreign'))->toBeNull()
        ->and($view->neighbourhood($scene['viewer'], $scene['realm'], 'p-secret'))->toBeNull()
        ->and($view->neighbourhood($scene['viewer'], $scene['realm'], 'p-a'))->not->toBeNull();
});

/**
 * Create an edge by hand with the provenance of a shared note of the author, so only the case under test can hide it.
 *
 * @param array{realm: Realm, author: User} $scene
 */
function graphViewRawEdge(array $scene, string $type, string $from, string $toLabel, string $to): void
{
    $note = graphViewNote($scene['author'], $scene['realm']);
    queryingCypher(
        "MATCH (a {id: \$from}) MERGE (b:`{$toLabel}` {id: \$to}) SET b.realm_id = \$realm, b.name = 'Bad'
        CREATE (a)-[:`{$type}` {id: 'bad-edge', realm_id: \$realm, visibility: 'shared', author_id: \$author, source_note_id: \$note, origin: 'user', valid_from: datetime('2020-01-01T00:00:00Z')}]->(b)",
        ['from' => $from, 'to' => $to, 'realm' => $scene['realm']->id, 'author' => $scene['author']->id, 'note' => $note->id],
    );
}

it('leaves out what the user may not see, in the neighbourhood and in the overview', function (RealmRole $role, Closure $arrange) {
    $scene = graphViewScene($role);
    queryingWrite(graphViewNote($scene['viewer'], $scene['realm']), ['p-me' => ['Person', 'Me'], 'a-ok' => ['Artist', 'Ok']], [['LIKES', 'p-me', 'a-ok']]);
    $arrange($scene);

    $view = app(GraphView::class);
    $neighbourhood = $view->neighbourhood($scene['viewer'], $scene['realm'], 'p-me');
    $overview = $view->overview($scene['viewer'], $scene['realm']);

    foreach ([$neighbourhood, $overview] as $slice) {
        expect(graphViewNodeIds($slice))->toBe(['a-ok', 'p-me'])
            ->and(graphViewEdges($slice))->toBe(['p-me LIKES a-ok']);
    }
})->with([
    'another user\'s private note' => [RealmRole::ReaderAll, function (array $scene) {
        queryingWrite(graphViewNote($scene['author'], $scene['realm'], private: true), ['p-me' => ['Person', 'Me'], 'x-bad' => ['Artist', 'Bad']], [['LIKES', 'p-me', 'x-bad']]);
    }],
    'a fact a reader_own user did not author' => [RealmRole::ReaderOwn, function (array $scene) {
        queryingWrite(graphViewNote($scene['author'], $scene['realm']), ['p-me' => ['Person', 'Me'], 'x-bad' => ['Artist', 'Bad']], [['LIKES', 'p-me', 'x-bad']]);
    }],
    'a hidden edge' => [RealmRole::ReaderAll, function (array $scene) {
        queryingWrite(graphViewNote($scene['author'], $scene['realm']), ['p-me' => ['Person', 'Me'], 'x-bad' => ['Artist', 'Bad']], [['LIKES', 'p-me', 'x-bad']]);
        queryingCypher("MATCH ({id: 'p-me'})-[r]->({id: 'x-bad'}) SET r.hidden_for = \$user", ['user' => $scene['author']->id]);
    }],
    'a closed edge' => [RealmRole::ReaderAll, function (array $scene) {
        queryingWrite(graphViewNote($scene['author'], $scene['realm']), ['p-me' => ['Person', 'Me'], 'x-bad' => ['Artist', 'Bad']], [['LIKES', 'p-me', 'x-bad']]);
        queryingCypher("MATCH ({id: 'p-me'})-[r]->({id: 'x-bad'}) SET r.valid_to = datetime('2021-01-01T00:00:00Z')");
    }],
    'a MENTIONED_IN edge' => [RealmRole::ReaderAll, fn (array $scene) => graphViewRawEdge($scene, 'MENTIONED_IN', 'p-me', 'Artist', 'x-bad')],
    'a SAME_AS edge' => [RealmRole::ReaderAll, fn (array $scene) => graphViewRawEdge($scene, 'SAME_AS', 'p-me', 'Artist', 'x-bad')],
    'a Note node' => [RealmRole::ReaderAll, fn (array $scene) => graphViewRawEdge($scene, 'LIKES', 'p-me', 'Note', 'x-bad')],
    'another realm' => [RealmRole::ReaderAll, function (array $scene) {
        $foreign = graphViewNote($scene['viewer'], $scene['otherRealm']);
        queryingWrite($foreign, ['x-hub' => ['Person', 'Hub'], 'x-bad' => ['Artist', 'Bad']], [['LIKES', 'x-hub', 'x-bad']]);
        queryingCypher(
            "MATCH (me {id: 'p-me'}), (bad {id: 'x-bad'})
            CREATE (me)-[:LIKES {id: 'stray', realm_id: \$other, visibility: 'shared', author_id: \$viewer, source_note_id: \$note, origin: 'user', valid_from: datetime('2020-01-01T00:00:00Z')}]->(bad)",
            ['other' => $scene['otherRealm']->id, 'viewer' => $scene['viewer']->id, 'note' => $foreign->id],
        );
    }],
]);

it('returns at most the neighbour limit, ordered by name then id, and marks the neighbourhood as cut', function () {
    $scene = graphViewScene();
    queryingWrite(graphViewNote($scene['author'], $scene['realm']), [
        'p-hub' => ['Person', 'Hub'],
        'a-5' => ['Artist', 'Echo'], 'a-4' => ['Artist', 'Bravo'], 'a-3' => ['Artist', 'Alpha'], 'a-2' => ['Artist', 'Bravo'], 'a-1' => ['Artist', 'Delta'],
    ], [['LIKES', 'p-hub', 'a-1'], ['LIKES', 'p-hub', 'a-2'], ['LIKES', 'p-hub', 'a-3'], ['LIKES', 'p-hub', 'a-4'], ['LIKES', 'p-hub', 'a-5']]);

    $slice = (new GraphView(app(GraphTraversal::class), neighbourLimit: 3))->neighbourhood($scene['viewer'], $scene['realm'], 'p-hub');
    $full = (new GraphView(app(GraphTraversal::class), neighbourLimit: 5))->neighbourhood($scene['viewer'], $scene['realm'], 'p-hub');

    expect(array_column($slice->nodes, 'id'))->toBe(['p-hub', 'a-3', 'a-2', 'a-4'])
        ->and(graphViewEdges($slice))->toBe(['p-hub LIKES a-2', 'p-hub LIKES a-3', 'p-hub LIKES a-4'])
        ->and($slice->cut)->toBeTrue()
        ->and($full->cut)->toBeFalse()
        ->and($full->nodes)->toHaveCount(6);
});

it('returns every visible node and edge of the realm in the overview when it is within the limit', function () {
    $scene = graphViewScene();
    queryingWrite(graphViewNote($scene['author'], $scene['realm']), ['p-a' => ['Person', 'Ann'], 'a-x' => ['Artist', 'X']], [['LIKES', 'p-a', 'a-x']]);
    queryingWrite(graphViewNote($scene['author'], $scene['realm']), ['p-b' => ['Person', 'Ben'], 'w-y' => ['Work', 'Y'], 'a-x' => ['Artist', 'X']], [['OWNS', 'p-b', 'w-y'], ['MADE', 'a-x', 'w-y']]);

    $slice = (new GraphView(app(GraphTraversal::class), overviewLimit: 4))->overview($scene['viewer'], $scene['realm']);

    expect($slice->node)->toBeNull()
        ->and($slice->cut)->toBeFalse()
        ->and(graphViewNodeIds($slice))->toBe(['a-x', 'p-a', 'p-b', 'w-y'])
        ->and(graphViewEdges($slice))->toBe(['a-x MADE w-y', 'p-a LIKES a-x', 'p-b OWNS w-y'])
        ->and($slice->toArray()['nodes'])->toContain(['id' => 'w-y', 'label' => 'Work', 'name' => 'Y', 'details' => []]);
});

it('keeps the best connected nodes above the overview limit, ties by id, with only the edges between them', function () {
    $scene = graphViewScene();
    queryingWrite(graphViewNote($scene['author'], $scene['realm']), [
        'p-a' => ['Person', 'Ann'], 'p-b' => ['Person', 'Ben'], 'p-c' => ['Person', 'Cas'],
        'a-x' => ['Artist', 'X'], 'a-y' => ['Artist', 'Y'], 'a-z' => ['Artist', 'Z'],
    ], [
        ['LIKES', 'p-a', 'a-x'], ['LIKES', 'p-a', 'a-y'], ['LIKES', 'p-a', 'a-z'],
        ['LIKES', 'p-b', 'a-x'], ['LIKES', 'p-b', 'a-y'],
        ['LIKES', 'p-c', 'a-z'],
    ]);

    $slice = (new GraphView(app(GraphTraversal::class), overviewLimit: 3))->overview($scene['viewer'], $scene['realm']);

    expect($slice->cut)->toBeTrue()
        ->and($slice->node)->toBeNull()
        ->and(graphViewNodeIds($slice))->toBe(['a-x', 'a-y', 'p-a'])
        ->and(graphViewEdges($slice))->toBe(['p-a LIKES a-x', 'p-a LIKES a-y']);
});
