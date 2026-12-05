<?php

use App\Graph\GraphSchema;
use Tests\Support\RefreshesGraph;

uses(RefreshesGraph::class);

beforeEach(function () {
    $this->dropSchema = function () {
        foreach ($this->graph()->run('SHOW CONSTRAINTS YIELD name') as $row) {
            $this->graph()->run('DROP CONSTRAINT `'.$row->get('name').'`');
        }
        foreach ($this->graph()->run("SHOW INDEXES YIELD name, type WHERE type <> 'LOOKUP'") as $row) {
            $this->graph()->run('DROP INDEX `'.$row->get('name').'`');
        }
    };
    ($this->dropSchema)();
});

afterEach(function () {
    ($this->dropSchema)();
});

/**
 * @return array{constraints: list<string>, indexes: array<string, list<string>>}
 */
function schemaState(): array
{
    $client = app(App\Graph\Neo4jConnection::class)->client();
    $constraints = [];
    foreach ($client->run("SHOW CONSTRAINTS YIELD name, labelsOrTypes, properties WHERE properties = ['id']") as $row) {
        $constraints[] = $row->get('labelsOrTypes')->first();
    }
    $indexes = [];
    foreach ($client->run('SHOW INDEXES YIELD name, type, labelsOrTypes, properties WHERE type <> "LOOKUP"') as $row) {
        $indexes[$row->get('name')] = [$row->get('type'), implode(',', $row->get('labelsOrTypes')->toArray()), implode(',', $row->get('properties')->toArray())];
    }
    sort($constraints);

    return ['constraints' => $constraints, 'indexes' => $indexes];
}

it('creates an id constraint and a realm index per label and the entity_names fulltext index', function () {
    app(GraphSchema::class)->apply();

    $state = schemaState();
    $labels = app(App\Graph\Ontology::class)->labels();
    sort($labels);
    $entityLabels = array_values(array_filter($labels, fn ($l) => $l !== 'Note'));

    expect($state['constraints'])->toBe($labels)
        ->and($state['indexes'])->toHaveKey('entity_names')
        ->and($state['indexes']['entity_names'][0])->toBe('FULLTEXT')
        ->and(explode(',', $state['indexes']['entity_names'][1]))->toEqualCanonicalizing($entityLabels)
        ->and(explode(',', $state['indexes']['entity_names'][2]))->toEqualCanonicalizing(['name', 'title', 'aliases']);

    foreach ($labels as $label) {
        expect($state['indexes'])->toHaveKey("{$label}_realm_id");
    }
});

it('changes nothing when applied twice', function () {
    $first = app(GraphSchema::class)->apply();
    $before = schemaState();
    $second = app(GraphSchema::class)->apply();

    expect($first)->not->toBeEmpty()
        ->and($second)->toBe([])
        ->and(schemaState())->toBe($before);
});

it('gives a label added to the ontology its constraint and index on the next apply', function () {
    app(GraphSchema::class)->apply();

    config(['ontology.labels.Gadget' => ['naming_property' => 'name', 'properties' => ['name', 'aliases']]]);
    $created = app(GraphSchema::class)->apply();
    $state = schemaState();

    expect($created)->not->toBeEmpty()
        ->and($state['constraints'])->toContain('Gadget')
        ->and($state['indexes'])->toHaveKey('Gadget_realm_id')
        ->and($state['indexes']['entity_names'][1])->toContain('Gadget');
});

it('prints what the graph-schema command created', function () {
    $this->artisan('ithildin:graph-schema')
        ->expectsOutputToContain('entity_names')
        ->assertSuccessful();

    $this->artisan('ithildin:graph-schema')
        ->expectsOutputToContain('Nothing to change')
        ->assertSuccessful();
});

it('creates a range index on the edge id of every relationship type, once', function () {
    app(GraphSchema::class)->apply();
    $state = schemaState();

    foreach (app(App\Graph\Ontology::class)->relationshipTypes() as $type) {
        expect($state['indexes'])->toHaveKey("rel_{$type}_id")
            ->and($state['indexes']["rel_{$type}_id"])->toBe(['RANGE', $type, 'id']);
    }

    expect(app(GraphSchema::class)->apply())->toBe([]);
});

it('gives a relationship type added to the ontology its id index on the next apply', function () {
    app(GraphSchema::class)->apply();

    config(['ontology.relationships.TINKERS_WITH' => ['from' => ['Person'], 'to' => ['Work']]]);

    expect(app(GraphSchema::class)->apply())->toBe(['rel_TINKERS_WITH_id']);
});
