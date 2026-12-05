<?php

use App\Graph\EdgeWrite;
use App\Graph\GraphSchema;
use App\Graph\GraphWrite;
use App\Graph\GraphWriter;
use App\Graph\NodeWrite;
use App\Graph\Provenance;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Querying\ToolContext;
use App\Querying\ToolResult;
use App\Querying\Tools\CommonNeighbors;
use App\Querying\Tools\FindEntity;
use App\Querying\Tools\GetNeighbors;
use App\Querying\Tools\ShortestPath;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

require_once __DIR__.'/../../Fixtures/querying/graph.php';

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(fn () => app(GraphSchema::class)->apply());

/**
 * The role matrix scene with graph facts: per note kind of the realm, Hub and Fan both like the artist of that kind,
 * sourced from that note; a fact from a shared note hidden for a third user; and, from the other realm, its own trio plus
 * a stray LIKES edge of the other realm and a cross-realm SAME_AS link that both touch Hub.
 *
 * @return array{context: ToolContext, kinds: array<string, string>}
 */
function permissionGraphScene(?RealmRole $role, bool $globalAdmin): array
{
    $scene = roleMatrixScene($role, $globalAdmin);
    $kinds = [];

    foreach ($scene['notes'] as $kind => $note) {
        $kinds[$note->id] = $kind;

        if ($kind === 'other realm') {
            queryingWrite($note, ['x-hub' => ['Person', 'Hub'], 'x-artist' => ['Artist', 'Artist other realm']], [['LIKES', 'x-hub', 'x-artist']]);

            continue;
        }

        $artist = 'a-'.str_replace(' ', '-', $kind);
        queryingWrite($note, ['p-hub' => ['Person', 'Hub'], 'p-fan' => ['Person', 'Fan'], $artist => ['Artist', "Artist {$kind}"]], [
            ['LIKES', 'p-hub', $artist],
            ['LIKES', 'p-fan', $artist],
        ]);
    }

    $hidden = Note::factory()->create(['realm_id' => $scene['realm']->id, 'author_id' => User::factory()->create()->id]);
    $kinds[$hidden->id] = 'hidden';
    queryingWrite($hidden, ['p-hub' => ['Person', 'Hub'], 'p-fan' => ['Person', 'Fan'], 'a-hidden' => ['Artist', 'Secret band']], [
        ['LIKES', 'p-hub', 'a-hidden'],
        ['LIKES', 'p-fan', 'a-hidden'],
    ]);
    queryingCypher('MATCH ()-[r:LIKES {source_note_id: $note}]->() SET r.hidden_for = $user', ['note' => $hidden->id, 'user' => User::factory()->create()->id]);

    $other = $scene['notes']['other realm'];
    queryingCypher(
        "MATCH (hub {id: 'p-hub'}), (x {id: 'x-artist'}), (xh {id: 'x-hub'})
        CREATE (hub)-[:LIKES {id: 'stray', realm_id: \$other, visibility: 'shared', author_id: \$me, source_note_id: \$note, valid_from: datetime('2020-01-01T00:00:00Z')}]->(x)
        CREATE (hub)-[:SAME_AS {id: 'link', realm_id: \$realm, linked_realm_id: \$other, visibility: 'shared', author_id: \$me, source_note_id: 'same-as', valid_from: datetime('2020-01-01T00:00:00Z')}]->(xh)",
        ['other' => $other->realm_id, 'realm' => $scene['realm']->id, 'me' => $scene['user']->id, 'note' => $other->id],
    );
    $kinds['same-as'] = 'same as';

    return ['context' => new ToolContext($scene['user'], $scene['realm']), 'kinds' => $kinds];
}

/**
 * The kinds a role may see, plus the hidden fact for those who see facts hidden for others, sorted.
 *
 * @param list<string> $expected
 * @return list<string>
 */
function permissionVisibleKinds(array $expected, ?RealmRole $role, bool $globalAdmin): array
{
    $sees = $globalAdmin || $role === RealmRole::RealmAdmin ? [...$expected, 'hidden'] : $expected;
    sort($sees);

    return $sees;
}

/**
 * The note kinds of the cited edges, sorted and unique.
 *
 * @param array<string, string> $kinds
 * @return list<string>
 */
function permissionEdgeKinds(ToolResult $result, array $kinds): array
{
    return collect($result->edges)->map(fn (array $edge) => $kinds[$edge['source_note_id']])->unique()->sort()->values()->all();
}

/**
 * The kind of an artist id: `a-own-shared` is `own shared`.
 */
function permissionArtistKind(string $id): string
{
    return str_replace('-', ' ', substr($id, 2));
}

it('lets find_entity return only the entities the role may see', function (?RealmRole $role, bool $globalAdmin, array $expected) {
    $scene = permissionGraphScene($role, $globalAdmin);

    $result = app(FindEntity::class)->run($scene['context'], ['name' => 'artist']);
    $found = collect(queryingPayload($result)['entities'])->pluck('id')->map(permissionArtistKind(...))->sort()->values()->all();

    expect($found)->toBe(collect($expected)->sort()->values()->all())
        ->and(collect($result->nodes)->pluck('id')->all())->not->toContain('x-artist');
})->with('role matrix');

it('lets get_neighbors return only the edges and nodes the role may see', function (?RealmRole $role, bool $globalAdmin, array $expected) {
    $scene = permissionGraphScene($role, $globalAdmin);

    $result = app(GetNeighbors::class)->run($scene['context'], ['id' => 'p-hub', 'depth' => 2]);
    $visible = permissionVisibleKinds($expected, $role, $globalAdmin);

    expect(permissionEdgeKinds($result, $scene['kinds']))->toBe($visible)
        ->and(collect($result->nodes)->pluck('id')->all())->not->toContain('x-artist')
        ->and(collect($result->nodes)->pluck('id')->all())->not->toContain('x-hub');

    if ($expected === []) {
        expect($result->payload)->toContain('not found');
    }
})->with('role matrix');

it('lets get_neighbors show the enrichment edges of a film only to members who see a user edge of that film', function (?RealmRole $role, bool $globalAdmin, array $expected) {
    $scene = roleMatrixScene($role, $globalAdmin);
    $stranger = User::factory()->create();
    $context = new ToolContext($scene['user'], $scene['realm']);
    $seen = [];

    foreach ($scene['notes'] as $kind => $note) {
        $film = 'f-'.str_replace(' ', '-', $kind);
        $fan = "p-fan-{$note->realm_id}";
        queryingWrite($note, [$fan => ['Person', 'Fan'], $film => ['Work', "Film {$kind}"]], [['LIKES', $fan, $film]]);
        app(GraphWriter::class)->write(new GraphWrite(
            realmId: $note->realm_id,
            provenance: new Provenance(
                authorId: $stranger->id,
                visibility: NoteVisibility::Shared,
                origin: 'enrichment',
                enrichmentId: crc32($film) % 100000,
                enrichmentSource: 'tmdb',
                externalId: '603',
                enrichedNodeId: $film,
            ),
            nodes: [new NodeWrite('Genre', "g-{$film}", ['name' => "Genre {$kind}"], createOnly: true)],
            edges: [new EdgeWrite('HAS_GENRE', $film, "g-{$film}")],
        ));

        $result = app(GetNeighbors::class)->run($context, ['id' => $film, 'depth' => 1]);
        if (collect($result->edges)->contains(fn (array $edge) => $edge['origin'] === 'enrichment' && $edge['to'] === "g-{$film}")) {
            $seen[] = $kind;
        }
    }

    sort($seen);

    expect($seen)->toBe(collect($expected)->sort()->values()->all());
})->with('role matrix');

it('lets shortest_path reach only the artists the role may see', function (?RealmRole $role, bool $globalAdmin, array $expected) {
    $scene = permissionGraphScene($role, $globalAdmin);
    $reached = [];

    foreach (['own shared', 'own private', 'others shared', 'others private', 'hidden'] as $kind) {
        $result = app(ShortestPath::class)->run($scene['context'], ['a' => 'p-hub', 'b' => 'a-'.str_replace(' ', '-', $kind)]);

        if (! $result->error && $result->edges !== []) {
            $reached[] = $kind;
            expect(permissionEdgeKinds($result, $scene['kinds']))->toBe([$kind]);
        }
    }

    sort($reached);
    expect($reached)->toBe(permissionVisibleKinds($expected, $role, $globalAdmin));
})->with('role matrix');

it('lets common_neighbors return only the shared neighbours the role may see', function (?RealmRole $role, bool $globalAdmin, array $expected) {
    $scene = permissionGraphScene($role, $globalAdmin);

    $result = app(CommonNeighbors::class)->run($scene['context'], ['a' => 'p-hub', 'b' => 'p-fan']);
    $neighbours = $result->error ? [] : collect(queryingPayload($result)['neighbours'])->pluck('id')->map(fn (string $id) => $id === 'a-hidden' ? 'hidden' : permissionArtistKind($id))->sort()->values()->all();
    $visible = permissionVisibleKinds($expected, $role, $globalAdmin);

    expect($neighbours)->toBe($visible)
        ->and(permissionEdgeKinds($result, $scene['kinds']))->toBe($visible);
})->with('role matrix');

it('never follows a cross-realm SAME_AS edge or a stray edge of another realm, even for a global admin', function () {
    $scene = permissionGraphScene(null, true);

    $neighbours = app(GetNeighbors::class)->run($scene['context'], ['id' => 'p-hub', 'depth' => 2]);

    expect(collect($neighbours->edges)->pluck('id')->all())->not->toContain('link')->not->toContain('stray')
        ->and(app(ShortestPath::class)->run($scene['context'], ['a' => 'p-hub', 'b' => 'x-hub'])->payload)->toContain('not found')
        ->and(app(GetNeighbors::class)->run($scene['context'], ['id' => 'p-hub', 'types' => ['SAME_AS']])->error)->toBeTrue();
});

/**
 * Two members of a fresh realm: an author who writes facts and a reader_all who reads them.
 *
 * @return array{author: User, reader: ToolContext, realm: Realm}
 */
function permissionRouteScene(): array
{
    $realm = Realm::factory()->create();
    $author = User::factory()->create();
    $reader = User::factory()->create();
    app(MembershipManager::class)->add($author, $realm, RealmRole::Contributor);
    app(MembershipManager::class)->add($reader, $realm, RealmRole::ReaderAll);

    return ['author' => $author, 'reader' => new ToolContext($reader, $realm), 'realm' => $realm];
}

/**
 * A note of the author in the realm, shared or private.
 */
function permissionRouteNote(array $scene, bool $private = false): Note
{
    $factory = Note::factory();

    return ($private ? $factory->private() : $factory)->create(['realm_id' => $scene['realm']->id, 'author_id' => $scene['author']->id]);
}

it('takes the longer visible path when the only short route runs through another member\'s private note', function () {
    $scene = permissionRouteScene();
    queryingWrite(permissionRouteNote($scene), ['p-a' => ['Person', 'Ann'], 'p-b' => ['Person', 'Ben'], 'p-c' => ['Person', 'Cas'], 'p-d' => ['Person', 'Dirk']], [
        ['PARENT_OF', 'p-a', 'p-c'], ['PARENT_OF', 'p-c', 'p-d'], ['PARENT_OF', 'p-d', 'p-b'],
    ]);
    queryingWrite(permissionRouteNote($scene, private: true), ['p-a' => ['Person', 'Ann'], 'p-b' => ['Person', 'Ben']], [['SIBLING_OF', 'p-a', 'p-b']]);

    $asAuthor = app(ShortestPath::class)->run(new ToolContext($scene['author'], $scene['realm']), ['a' => 'p-a', 'b' => 'p-b']);
    $asReader = app(ShortestPath::class)->run($scene['reader'], ['a' => 'p-a', 'b' => 'p-b']);

    expect(queryingPayload($asAuthor)['hops'])->toBe(1)
        ->and(queryingPayload($asReader)['hops'])->toBe(3)
        ->and(collect($asReader->edges)->pluck('type')->unique()->all())->toBe(['PARENT_OF']);
});

it('finds no path when the only route runs through another member\'s private note', function () {
    $scene = permissionRouteScene();
    queryingWrite(permissionRouteNote($scene), ['p-a' => ['Person', 'Ann'], 'a-x' => ['Artist', 'X']], [['LIKES', 'p-a', 'a-x']]);
    queryingWrite(permissionRouteNote($scene), ['p-b' => ['Person', 'Ben'], 'a-y' => ['Artist', 'Y']], [['LIKES', 'p-b', 'a-y']]);
    queryingWrite(permissionRouteNote($scene, private: true), ['p-a' => ['Person', 'Ann'], 'p-b' => ['Person', 'Ben']], [['SIBLING_OF', 'p-a', 'p-b']]);

    $result = app(ShortestPath::class)->run($scene['reader'], ['a' => 'p-a', 'b' => 'p-b']);

    expect($result->error)->toBeFalse()
        ->and(queryingPayload($result)['hops'])->toBeNull()
        ->and($result->edges)->toBe([]);
});

it('does not use a closed edge for a path or a common neighbour', function () {
    $scene = permissionRouteScene();
    queryingWrite(permissionRouteNote($scene), ['p-a' => ['Person', 'Ann'], 'p-b' => ['Person', 'Ben'], 'a-x' => ['Artist', 'X'], 'p-c' => ['Person', 'Cas']], [
        ['LIKES', 'p-a', 'a-x'], ['LIKES', 'p-b', 'a-x'], ['PARENT_OF', 'p-a', 'p-c'], ['PARENT_OF', 'p-c', 'p-b'],
    ]);
    queryingCypher("MATCH ({id: 'p-b'})-[r:LIKES]->({id: 'a-x'}) SET r.valid_to = datetime('2020-01-01T00:00:00Z')");

    $path = app(ShortestPath::class)->run($scene['reader'], ['a' => 'p-a', 'b' => 'p-b']);
    $common = app(CommonNeighbors::class)->run($scene['reader'], ['a' => 'p-a', 'b' => 'p-b']);

    expect(collect($path->edges)->pluck('type')->all())->toBe(['PARENT_OF', 'PARENT_OF'])
        ->and(collect(queryingPayload($common)['neighbours'])->pluck('id')->all())->toBe(['p-c']);
});

it('gives no common neighbour through another member\'s private note', function () {
    $scene = permissionRouteScene();
    queryingWrite(permissionRouteNote($scene), ['p-a' => ['Person', 'Ann'], 'p-b' => ['Person', 'Ben'], 'a-x' => ['Artist', 'X']], [['LIKES', 'p-b', 'a-x'], ['SIBLING_OF', 'p-a', 'p-b']]);
    queryingWrite(permissionRouteNote($scene, private: true), ['p-a' => ['Person', 'Ann'], 'a-x' => ['Artist', 'X']], [['LIKES', 'p-a', 'a-x']]);

    $asAuthor = app(CommonNeighbors::class)->run(new ToolContext($scene['author'], $scene['realm']), ['a' => 'p-a', 'b' => 'p-b']);
    $asReader = app(CommonNeighbors::class)->run($scene['reader'], ['a' => 'p-a', 'b' => 'p-b']);

    expect(collect(queryingPayload($asAuthor)['neighbours'])->pluck('id')->all())->toBe(['a-x'])
        ->and(queryingPayload($asReader)['neighbours'])->toBe([]);
});

it('gives the same not found for an id of another realm, an invisible node and an unknown id', function (string $tool, array $arguments) {
    $scene = permissionRouteScene();
    queryingWrite(permissionRouteNote($scene), ['p-a' => ['Person', 'Ann'], 'a-x' => ['Artist', 'X']], [['LIKES', 'p-a', 'a-x']]);
    queryingWrite(permissionRouteNote($scene, private: true), ['p-secret' => ['Person', 'Secret']], [['LIKES', 'p-secret', 'a-x']]);
    $foreign = queryingContributor();
    queryingWrite($foreign['note'], ['p-foreign' => ['Person', 'Foreign'], 'a-f' => ['Artist', 'F']], [['LIKES', 'p-foreign', 'a-f']]);

    $payloads = collect(['p-foreign', 'p-secret', 'p-unknown'])->map(function (string $id) use ($scene, $tool, $arguments) {
        $result = app($tool)->run($scene['reader'], array_map(fn (string $value) => $value === '?' ? $id : $value, $arguments));

        expect($result->error)->toBeTrue()->and($result->nodes)->toBe([])->and($result->edges)->toBe([]);

        return str_replace($id, '?', $result->payload);
    });

    expect($payloads->unique()->all())->toHaveCount(1)
        ->and($payloads->first())->toContain('not found');
})->with([
    'get_neighbors' => [GetNeighbors::class, ['id' => '?']],
    'shortest_path' => [ShortestPath::class, ['a' => 'p-a', 'b' => '?']],
    'common_neighbors' => [CommonNeighbors::class, ['a' => '?', 'b' => 'p-a']],
]);
