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
