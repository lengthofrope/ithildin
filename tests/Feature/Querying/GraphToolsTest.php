<?php

use App\Graph\GraphSchema;
use App\Graph\NodeSearch;
use App\Querying\ToolContext;
use App\Querying\Tools\CommonNeighbors;
use App\Querying\Tools\FindEntity;
use App\Querying\Tools\GetNeighbors;
use App\Querying\Tools\ShortestPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

require_once __DIR__.'/../../Fixtures/querying/graph.php';

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(fn () => app(GraphSchema::class)->apply());

it('searches every entity label with the prefix query', function () {
    $scene = queryingContributor();
    queryingWrite($scene['note'], [
        'p-bas' => ['Person', 'Bas de Kort'],
        'a-bass' => ['Artist', 'Bassnectar'],
        'w-bass' => ['Work', 'Bass Culture'],
        'g-jazz' => ['Genre', 'Jazz'],
    ], [['LIKES', 'p-bas', 'a-bass'], ['OWNS', 'p-bas', 'w-bass'], ['LIKES', 'p-bas', 'g-jazz']]);

    $found = app(NodeSearch::class)->anyLabel($scene['user'], $scene['realm'], 'bas');

    expect(collect($found)->pluck('label', 'id')->sortKeys()->all())->toBe(['a-bass' => 'Artist', 'p-bas' => 'Person', 'w-bass' => 'Work']);
});

it('describes find_entity with a required name', function () {
    $tool = app(FindEntity::class);

    expect($tool->name())->toBe('find_entity')
        ->and($tool->description())->not->toBeEmpty()
        ->and($tool->parameters()['required'])->toBe(['name']);
});

it('returns id, label, name and aliases per entity and cites the nodes', function () {
    $scene = queryingContributor();
    queryingWrite($scene['note'], ['p-bas' => ['Person', 'Bas'], 'a-ph' => ['Artist', 'Portishead']], [['LIKES', 'p-bas', 'a-ph']]);
    queryingCypher("MATCH (a {id: 'a-ph'}) SET a.aliases = ['Beth Gibbons band']");

    $result = app(FindEntity::class)->run(new ToolContext($scene['user'], $scene['realm']), ['name' => 'portis']);

    expect($result->error)->toBeFalse()
        ->and(queryingPayload($result))->toBe(['entities' => [
            ['id' => 'a-ph', 'label' => 'Artist', 'name' => 'Portishead', 'aliases' => ['Beth Gibbons band']],
        ]])
        ->and($result->nodes)->toBe([['id' => 'a-ph', 'label' => 'Artist', 'name' => 'Portishead', 'origin' => 'user']]);
});

it('matches an entity on an alias', function () {
    $scene = queryingContributor();
    queryingWrite($scene['note'], ['p-bas' => ['Person', 'Bas'], 'a-ph' => ['Artist', 'Portishead']], [['LIKES', 'p-bas', 'a-ph']]);
    queryingCypher("MATCH (a {id: 'a-ph'}) SET a.aliases = ['Beth Gibbons band']");

    $result = app(FindEntity::class)->run(new ToolContext($scene['user'], $scene['realm']), ['name' => 'gibbons']);

    expect(collect(queryingPayload($result)['entities'])->pluck('id')->all())->toBe(['a-ph']);
});

it('returns an empty list when nothing matches and an error without a name', function () {
    $scene = queryingContributor();
    $context = new ToolContext($scene['user'], $scene['realm']);

    expect(queryingPayload(app(FindEntity::class)->run($context, ['name' => 'nobody'])))->toBe(['entities' => []])
        ->and(app(FindEntity::class)->run($context, [])->error)->toBeTrue();
});

/**
 * Bas likes Portishead and owns Dummy, Portishead made Dummy and has the genre trip hop; all from one shared note.
 *
 * @return array{context: ToolContext, note: \App\Models\Note}
 */
function queryingMusicScene(): array
{
    $scene = queryingContributor();
    queryingWrite($scene['note'], [
        'p-bas' => ['Person', 'Bas'],
        'a-ph' => ['Artist', 'Portishead'],
        'w-dummy' => ['Work', 'Dummy'],
        'g-trip' => ['Genre', 'Trip hop'],
    ], [['LIKES', 'p-bas', 'a-ph'], ['OWNS', 'p-bas', 'w-dummy'], ['MADE', 'a-ph', 'w-dummy'], ['HAS_GENRE', 'a-ph', 'g-trip']]);

    return ['context' => new ToolContext($scene['user'], $scene['realm']), 'note' => $scene['note']];
}

it('describes get_neighbors with an id, optional types and a depth of at most 2', function () {
    $tool = app(GetNeighbors::class);

    expect($tool->name())->toBe('get_neighbors')
        ->and($tool->parameters()['required'])->toBe(['id'])
        ->and($tool->parameters()['properties']['depth']['maximum'])->toBe(2);
});

it('returns the direct neighbours and their edges at depth 1 by default', function () {
    $scene = queryingMusicScene();

    $result = app(GetNeighbors::class)->run($scene['context'], ['id' => 'p-bas']);
    $payload = queryingPayload($result);

    expect($result->error)->toBeFalse()
        ->and($payload['node'])->toBe(['id' => 'p-bas', 'label' => 'Person', 'name' => 'Bas'])
        ->and(collect($payload['neighbours'])->sortBy('id')->values()->all())->toBe([
            ['id' => 'a-ph', 'label' => 'Artist', 'name' => 'Portishead', 'depth' => 1],
            ['id' => 'w-dummy', 'label' => 'Work', 'name' => 'Dummy', 'depth' => 1],
        ])
        ->and(collect($payload['edges'])->pluck('type')->sort()->values()->all())->toBe(['LIKES', 'OWNS']);

    $likes = collect($payload['edges'])->firstWhere('type', 'LIKES');
    expect($likes)->toMatchArray(['from' => 'p-bas', 'to' => 'a-ph', 'direction' => 'out', 'origin' => 'user', 'source_note_id' => $scene['note']->id, 'valid_to' => null])
        ->and($likes['id'])->toBeString()
        ->and($likes['valid_from'])->toBeString();
});

it('shows the describing properties of a node, such as the kind and year of a work, and leaves out empty ones', function () {
    $scene = queryingMusicScene();
    queryingCypher("MATCH (w {id: 'w-dummy'}) SET w.kind = 'LP, Album', w.year = '1994'");

    $payload = queryingPayload(app(GetNeighbors::class)->run($scene['context'], ['id' => 'p-bas']));

    expect(collect($payload['neighbours'])->firstWhere('id', 'w-dummy'))
        ->toEqual(['id' => 'w-dummy', 'label' => 'Work', 'name' => 'Dummy', 'kind' => 'LP, Album', 'year' => '1994', 'depth' => 1]);
});

it('cites the start node, the neighbours and the edges it returned', function () {
    $scene = queryingMusicScene();

    $result = app(GetNeighbors::class)->run($scene['context'], ['id' => 'p-bas']);

    expect(collect($result->nodes)->pluck('id')->sort()->values()->all())->toBe(['a-ph', 'p-bas', 'w-dummy'])
        ->and($result->nodes[0])->toHaveKeys(['id', 'label', 'name', 'origin'])
        ->and(collect($result->edges)->pluck('type')->sort()->values()->all())->toBe(['LIKES', 'OWNS'])
        ->and($result->edges[0])->toHaveKeys(['id', 'type', 'from', 'to', 'origin', 'source_note_id', 'valid_from', 'valid_to']);
});

it('marks an incoming edge with direction in', function () {
    $scene = queryingMusicScene();

    $payload = queryingPayload(app(GetNeighbors::class)->run($scene['context'], ['id' => 'w-dummy']));

    expect(collect($payload['edges'])->pluck('direction', 'type')->sortKeys()->all())->toBe(['MADE' => 'in', 'OWNS' => 'in']);
});

it('reaches two hops at depth 2', function () {
    $scene = queryingMusicScene();

    $payload = queryingPayload(app(GetNeighbors::class)->run($scene['context'], ['id' => 'p-bas', 'depth' => 2]));

    expect(collect($payload['neighbours'])->pluck('depth', 'id')->sortKeys()->all())->toBe(['a-ph' => 1, 'g-trip' => 2, 'w-dummy' => 1])
        ->and(collect($payload['edges'])->pluck('type')->sort()->values()->all())->toBe(['HAS_GENRE', 'LIKES', 'MADE', 'OWNS']);
});

it('follows only the asked relationship types, synonyms included', function () {
    $scene = queryingMusicScene();

    $payload = queryingPayload(app(GetNeighbors::class)->run($scene['context'], ['id' => 'p-bas', 'types' => ['loves']]));

    expect(collect($payload['neighbours'])->pluck('id')->all())->toBe(['a-ph']);
});

it('refuses an unknown relationship type', function (string $type) {
    $scene = queryingMusicScene();

    $result = app(GetNeighbors::class)->run($scene['context'], ['id' => 'p-bas', 'types' => [$type]]);

    expect($result->error)->toBeTrue()->and($result->payload)->toContain($type);
})->with(['unknown' => 'KNOWS_ABOUT', 'note mentions' => 'MENTIONED_IN', 'cross-realm links' => 'SAME_AS']);

it('refuses a depth of 0 or 3', function (int $depth) {
    $scene = queryingMusicScene();

    $result = app(GetNeighbors::class)->run($scene['context'], ['id' => 'p-bas', 'depth' => $depth]);

    expect($result->error)->toBeTrue()->and($result->payload)->toContain('depth');
})->with([0, 3]);

it('never returns note nodes or mentions', function () {
    $scene = queryingMusicScene();

    $payload = queryingPayload(app(GetNeighbors::class)->run($scene['context'], ['id' => 'a-ph', 'depth' => 2]));

    expect(collect($payload['neighbours'])->pluck('label')->unique()->sort()->values()->all())->toBe(['Genre', 'Person', 'Work'])
        ->and(collect($payload['edges'])->pluck('type')->all())->not->toContain('MENTIONED_IN');
});

it('gives not found for an unknown id', function () {
    $scene = queryingMusicScene();

    $result = app(GetNeighbors::class)->run($scene['context'], ['id' => 'nobody']);

    expect($result->error)->toBeTrue()->and($result->payload)->toContain('not found');
});

/**
 * A line of six people, each the parent of the next, from one shared note: p-1 to p-6 are five hops apart.
 */
function queryingFamilyLine(): ToolContext
{
    $scene = queryingContributor();
    $people = [];
    foreach (range(1, 6) as $n) {
        $people["p-{$n}"] = ['Person', "Person {$n}"];
    }
    queryingWrite($scene['note'], $people, array_map(fn (int $n) => ['PARENT_OF', 'p-'.$n, 'p-'.($n + 1)], range(1, 5)));

    return new ToolContext($scene['user'], $scene['realm']);
}

it('describes shortest_path with two required ids', function () {
    expect(app(ShortestPath::class)->name())->toBe('shortest_path')
        ->and(app(ShortestPath::class)->parameters()['required'])->toBe(['a', 'b'])
        ->and(ShortestPath::MAX_HOPS)->toBe(4);
});

it('returns the nodes and edges of a shortest path in order and cites them', function () {
    $scene = queryingMusicScene();

    $result = app(ShortestPath::class)->run($scene['context'], ['a' => 'p-bas', 'b' => 'g-trip']);
    $payload = queryingPayload($result);

    expect($result->error)->toBeFalse()
        ->and($payload['hops'])->toBe(2)
        ->and(collect($payload['nodes'])->pluck('id')->all())->toBe(['p-bas', 'a-ph', 'g-trip'])
        ->and(collect($payload['edges'])->pluck('type')->all())->toBe(['LIKES', 'HAS_GENRE'])
        ->and(collect($result->nodes)->pluck('id')->all())->toBe(['p-bas', 'a-ph', 'g-trip'])
        ->and(collect($result->edges)->pluck('type')->all())->toBe(['LIKES', 'HAS_GENRE']);
});

it('finds paths up to four hops and returns an empty result beyond', function () {
    $context = queryingFamilyLine();

    $four = app(ShortestPath::class)->run($context, ['a' => 'p-1', 'b' => 'p-5']);
    $five = app(ShortestPath::class)->run($context, ['a' => 'p-1', 'b' => 'p-6']);

    expect(queryingPayload($four)['hops'])->toBe(4)
        ->and($five->error)->toBeFalse()
        ->and(queryingPayload($five))->toMatchArray(['hops' => null, 'nodes' => [], 'edges' => []])
        ->and($five->nodes)->toBe([])
        ->and($five->edges)->toBe([]);
});

it('refuses equal ids', function () {
    $scene = queryingMusicScene();

    $result = app(ShortestPath::class)->run($scene['context'], ['a' => 'p-bas', 'b' => 'p-bas']);

    expect($result->error)->toBeTrue();
});

it('gives not found when either end is unknown', function () {
    $scene = queryingMusicScene();

    expect(app(ShortestPath::class)->run($scene['context'], ['a' => 'p-bas', 'b' => 'nobody'])->payload)->toContain('not found')
        ->and(app(ShortestPath::class)->run($scene['context'], ['a' => 'nobody', 'b' => 'p-bas'])->payload)->toContain('not found');
});

/**
 * Bas and Eva both like Portishead and both own Dummy, only Bas likes Massive Attack, and Eva dislikes Dummy too.
 */
function queryingSharedTasteScene(): ToolContext
{
    $scene = queryingContributor();
    queryingWrite($scene['note'], [
        'p-bas' => ['Person', 'Bas'],
        'p-eva' => ['Person', 'Eva'],
        'a-ph' => ['Artist', 'Portishead'],
        'a-ma' => ['Artist', 'Massive Attack'],
        'w-dummy' => ['Work', 'Dummy'],
    ], [
        ['LIKES', 'p-bas', 'a-ph'], ['LIKES', 'p-eva', 'a-ph'], ['LIKES', 'p-bas', 'a-ma'],
        ['OWNS', 'p-bas', 'w-dummy'], ['OWNS', 'p-eva', 'w-dummy'], ['DISLIKES', 'p-eva', 'w-dummy'],
    ]);

    return new ToolContext($scene['user'], $scene['realm']);
}

it('describes common_neighbors with two ids and an optional type', function () {
    $parameters = app(CommonNeighbors::class)->parameters();

    expect(app(CommonNeighbors::class)->name())->toBe('common_neighbors')
        ->and($parameters['required'])->toBe(['a', 'b'])
        ->and($parameters['properties'])->toHaveKey('type');
});

it('returns the nodes linked to both with the edges on each side and cites them', function () {
    $context = queryingSharedTasteScene();

    $result = app(CommonNeighbors::class)->run($context, ['a' => 'p-bas', 'b' => 'p-eva']);
    $payload = queryingPayload($result);
    $dummy = collect($payload['neighbours'])->firstWhere('id', 'w-dummy');

    expect($result->error)->toBeFalse()
        ->and(collect($payload['neighbours'])->pluck('id')->all())->toBe(['w-dummy', 'a-ph'])
        ->and(collect($dummy['edges_a'])->pluck('type')->all())->toBe(['OWNS'])
        ->and(collect($dummy['edges_b'])->pluck('type')->sort()->values()->all())->toBe(['DISLIKES', 'OWNS'])
        ->and(collect($result->nodes)->pluck('id')->sort()->values()->all())->toBe(['a-ph', 'p-bas', 'p-eva', 'w-dummy'])
        ->and($result->edges)->toHaveCount(5);
});

it('uses the type on both edges', function () {
    $context = queryingSharedTasteScene();

    $payload = queryingPayload(app(CommonNeighbors::class)->run($context, ['a' => 'p-bas', 'b' => 'p-eva', 'type' => 'likes']));

    expect(collect($payload['neighbours'])->pluck('id')->all())->toBe(['a-ph']);
});

it('refuses an unknown type and equal ids, and gives not found for an unknown id', function () {
    $context = queryingSharedTasteScene();
    $tool = app(CommonNeighbors::class);

    expect($tool->run($context, ['a' => 'p-bas', 'b' => 'p-eva', 'type' => 'KNOWS_ABOUT'])->error)->toBeTrue()
        ->and($tool->run($context, ['a' => 'p-bas', 'b' => 'p-bas'])->error)->toBeTrue()
        ->and($tool->run($context, ['a' => 'p-bas', 'b' => 'nobody'])->payload)->toContain('not found');
});
