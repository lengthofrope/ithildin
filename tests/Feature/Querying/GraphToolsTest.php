<?php

use App\Graph\GraphSchema;
use App\Graph\NodeSearch;
use App\Querying\ToolContext;
use App\Querying\Tools\FindEntity;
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
