<?php

use App\Extraction\ExtractionItemStatus;
use App\Extraction\ExtractionParser;
use App\Extraction\ParsedExtraction;

/**
 * Parse a response made of the given nodes, edges and new types, with Björk as the only candidate.
 *
 * @param list<array<string, mixed>> $nodes
 * @param list<array<string, mixed>> $edges
 * @param list<array<string, mixed>> $newTypes
 */
function parseExtraction(array $nodes, array $edges = [], array $newTypes = []): ParsedExtraction
{
    return app(ExtractionParser::class)->parse(
        ['nodes' => $nodes, 'edges' => $edges, 'new_types' => $newTypes],
        [['id' => 'artist-bjork', 'label' => 'Artist', 'name' => 'Björk']],
    );
}

/**
 * A node as the model returns it.
 *
 * @param array<string, mixed> $properties
 * @return array<string, mixed>
 */
function proposedNode(string $key, string $label, array $properties, ?string $id = null): array
{
    return ['key' => $key, 'id' => $id, 'label' => $label, 'properties' => $properties];
}

/**
 * An edge as the model returns it.
 *
 * @return array<string, mixed>
 */
function proposedEdge(string $from, string $type, string $to, ?string $validFrom = null, float $confidence = 0.8): array
{
    return ['from' => $from, 'type' => $type, 'to' => $to, 'valid_from' => $validFrom, 'confidence' => $confidence];
}

/**
 * The reasons in the report keyed by the dropped item's key.
 *
 * @return array<string, string>
 */
function droppedReasons(ParsedExtraction $parsed): array
{
    return array_column($parsed->dropped, 'reason', 'key');
}

beforeEach(function () {
    $this->anna = proposedNode('n1', 'Person', ['name' => 'Anna']);
    $this->bjork = proposedNode('n2', 'Artist', ['name' => 'Björk'], 'artist-bjork');
});

it('turns valid nodes and edges into proposed items with the candidate as suggested match', function () {
    $parsed = parseExtraction([$this->anna, $this->bjork], [proposedEdge('n1', 'LIKES', 'n2', '2019', 0.9)]);

    expect($parsed->items)->toBe([
        ['kind' => 'node', 'key' => 'n1', 'proposal' => ['label' => 'Person', 'properties' => ['name' => 'Anna']], 'suggested_match' => null, 'options' => null, 'confidence' => null, 'status' => ExtractionItemStatus::Proposed],
        ['kind' => 'node', 'key' => 'n2', 'proposal' => ['label' => 'Artist', 'properties' => ['name' => 'Björk']], 'suggested_match' => ['id' => 'artist-bjork', 'label' => 'Artist', 'name' => 'Björk'], 'options' => null, 'confidence' => null, 'status' => ExtractionItemStatus::Proposed],
        ['kind' => 'edge', 'key' => 'n1-LIKES->n2', 'proposal' => ['from' => 'n1', 'type' => 'LIKES', 'to' => 'n2', 'valid_from' => '2019'], 'suggested_match' => null, 'options' => null, 'confidence' => 0.9, 'status' => ExtractionItemStatus::Proposed],
    ])->and($parsed->dropped)->toBe([])->and($parsed->newTypes)->toBe([]);
});

it('maps a synonym to its canonical relationship type', function () {
    $parsed = parseExtraction([$this->anna, $this->bjork], [proposedEdge('n1', 'is_fan_of', 'n2')]);

    expect($parsed->items[2]['proposal']['type'])->toBe('LIKES')->and($parsed->items[2]['key'])->toBe('n1-LIKES->n2');
});

it('drops an edge with an unknown type into the report', function () {
    $parsed = parseExtraction([$this->anna, $this->bjork], [proposedEdge('n1', 'ADORES', 'n2')]);

    expect(array_column($parsed->items, 'kind'))->toBe(['node', 'node'])
        ->and($parsed->dropped)->toHaveCount(1)
        ->and($parsed->dropped[0])->toMatchArray(['kind' => 'edge', 'key' => 'n1-ADORES->n2', 'reason' => 'Unknown relationship type "ADORES".'])
        ->and($parsed->dropped[0]['item']['type'])->toBe('ADORES');
});

it('drops a node with an unknown label and every edge that uses it', function () {
    $parsed = parseExtraction(
        [$this->anna, proposedNode('n3', 'Spaceship', ['name' => 'Enterprise'])],
        [proposedEdge('n1', 'OWNS', 'n3')],
    );

    expect(array_column($parsed->items, 'key'))->toBe(['n1'])
        ->and(droppedReasons($parsed))->toBe([
            'n3' => 'Unknown label "Spaceship".',
            'n1-OWNS->n3' => 'Endpoint "n3" was dropped or does not exist.',
        ]);
});

it('drops an edge whose endpoints the relationship type does not allow', function () {
    $parsed = parseExtraction([$this->anna, $this->bjork], [proposedEdge('n2', 'LIVES_IN', 'n1')]);

    expect(droppedReasons($parsed))->toBe(['n2-LIVES_IN->n1' => 'LIVES_IN may not connect Artist to Person.']);
});

it('drops the note label and the relationship types only the app makes', function () {
    $parsed = parseExtraction(
        [$this->anna, proposedNode('n3', 'Note', ['text' => 'x']), proposedNode('n4', 'Person', ['name' => 'Anne'])],
        [proposedEdge('n1', 'SAME_AS', 'n4')],
    );

    expect(droppedReasons($parsed))->toBe([
        'n3' => 'Unknown label "Note".',
        'n1-SAME_AS->n4' => 'Relationship type SAME_AS cannot be proposed by extraction.',
    ]);
});

it('drops a node that names a candidate id that was not offered, and one whose label differs from its candidate', function () {
    $parsed = parseExtraction([
        proposedNode('n1', 'Person', ['name' => 'Anna'], 'person-from-elsewhere'),
        proposedNode('n2', 'Person', ['name' => 'Björk'], 'artist-bjork'),
    ]);

    expect($parsed->items)->toBe([])->and(droppedReasons($parsed))->toBe([
        'n1' => 'Unknown candidate id "person-from-elsewhere".',
        'n2' => 'Label Person does not match candidate artist-bjork (Artist).',
    ]);
});

it('drops a node without its naming property and a repeated key', function () {
    $parsed = parseExtraction([
        proposedNode('n1', 'Person', ['birth_year' => 1990]),
        $this->bjork,
        proposedNode('n2', 'Person', ['name' => 'Cas']),
    ]);

    expect(array_column($parsed->items, 'key'))->toBe(['n2'])->and(droppedReasons($parsed))->toBe([
        'n1' => 'Missing the naming property "name" of Person.',
        'n2' => 'Repeated key "n2".',
    ]);
});

it('keeps a node but drops and reports a property its label does not allow', function () {
    $parsed = parseExtraction([proposedNode('n1', 'Person', ['name' => 'Anna', 'mood' => 'happy'])]);

    expect($parsed->items[0]['proposal']['properties'])->toBe(['name' => 'Anna'])
        ->and($parsed->dropped)->toHaveCount(1)
        ->and($parsed->dropped[0])->toMatchArray(['kind' => 'property', 'key' => 'n1', 'reason' => 'Person does not allow property "mood".']);
});

it('drops a repeated edge', function () {
    $parsed = parseExtraction([$this->anna, $this->bjork], [proposedEdge('n1', 'LIKES', 'n2'), proposedEdge('n1', 'LOVES', 'n2')]);

    expect(array_column($parsed->items, 'kind'))->toBe(['node', 'node', 'edge'])
        ->and(droppedReasons($parsed))->toBe(['n1-LIKES->n2' => 'Repeated key "n1-LIKES->n2".']);
});

it('keeps items that use a proposed new type as waiting for that type', function () {
    $parsed = parseExtraction(
        [$this->anna, proposedNode('n3', 'Vehicle', ['name' => 'Red bike']), proposedNode('n4', 'Collection', ['name' => 'Stamps'])],
        [proposedEdge('n1', 'RIDES', 'n3'), proposedEdge('n1', 'COLLECTS', 'n4'), proposedEdge('n1', 'OWNS', 'n3')],
        [
            ['kind' => 'label', 'name' => 'Vehicle', 'description' => 'Something to ride'],
            ['kind' => 'relationship', 'name' => 'RIDES', 'description' => 'A person rides a vehicle'],
            ['kind' => 'relationship', 'name' => 'COLLECTS', 'description' => 'A person collects things'],
        ],
    );

    expect(array_column($parsed->items, 'status', 'key'))->toBe([
        'n1' => ExtractionItemStatus::Proposed,
        'n3' => ExtractionItemStatus::WaitingType,
        'n4' => ExtractionItemStatus::Proposed,
        'n1-RIDES->n3' => ExtractionItemStatus::WaitingType,
        'n1-COLLECTS->n4' => ExtractionItemStatus::WaitingType,
        'n1-OWNS->n3' => ExtractionItemStatus::WaitingType,
    ])->and($parsed->items[1]['proposal'])->toBe(['label' => 'Vehicle', 'properties' => ['name' => 'Red bike']])
        ->and($parsed->newTypes)->toBe([
            ['kind' => 'label', 'name' => 'Vehicle', 'description' => 'Something to ride'],
            ['kind' => 'relationship', 'name' => 'RIDES', 'description' => 'A person rides a vehicle'],
            ['kind' => 'relationship', 'name' => 'COLLECTS', 'description' => 'A person collects things'],
        ]);
});

it('ignores a proposed new type that already exists or has no usable name', function () {
    $parsed = parseExtraction(
        [$this->anna, $this->bjork],
        [proposedEdge('n1', 'IS_FAN_OF', 'n2')],
        [
            ['kind' => 'relationship', 'name' => 'is fan of', 'description' => 'Fan'],
            ['kind' => 'label', 'name' => 'Person', 'description' => 'A human'],
            ['kind' => 'label', 'name' => '!!!', 'description' => 'Nothing'],
        ],
    );

    expect($parsed->newTypes)->toBe([])
        ->and($parsed->items[2]['proposal']['type'])->toBe('LIKES')
        ->and(array_column($parsed->dropped, 'reason'))->toBe([
            'Relationship type IS_FAN_OF already exists.',
            'Label Person already exists.',
            'Label "!!!" has no usable name.',
        ])
        ->and(array_column($parsed->dropped, 'kind'))->toBe(['new_type', 'new_type', 'new_type']);
});

it('canonicalises the names of proposed new types and the items that use them', function () {
    $parsed = parseExtraction(
        [$this->anna, proposedNode('n3', 'motor vehicle', ['name' => 'Red bike'])],
        [proposedEdge('n1', 'rides a', 'n3')],
        [
            ['kind' => 'label', 'name' => 'motor vehicle', 'description' => 'Something with an engine'],
            ['kind' => 'relationship', 'name' => 'Rides-a', 'description' => 'A person rides something'],
        ],
    );

    expect(array_column($parsed->newTypes, 'name'))->toBe(['MotorVehicle', 'RIDES_A'])
        ->and($parsed->items[1]['proposal']['label'])->toBe('MotorVehicle')
        ->and($parsed->items[2]['proposal']['type'])->toBe('RIDES_A')
        ->and($parsed->items[2]['key'])->toBe('n1-RIDES_A->n3')
        ->and(array_column($parsed->items, 'status'))->toBe([ExtractionItemStatus::Proposed, ExtractionItemStatus::WaitingType, ExtractionItemStatus::WaitingType]);
});

it('reports only the reason a dropped node was dropped, not its properties', function () {
    $parsed = parseExtraction([proposedNode('n1', 'Person', ['name' => 'Anna', 'mood' => 'happy'], 'person-from-elsewhere')]);

    expect($parsed->dropped)->toHaveCount(1)->and($parsed->dropped[0]['kind'])->toBe('node');
});

it('drops an edge whose valid_from is not a real date', function (string $validFrom) {
    $parsed = parseExtraction([$this->anna, $this->bjork], [proposedEdge('n1', 'LIKES', 'n2', $validFrom)]);

    expect(array_column($parsed->items, 'kind'))->toBe(['node', 'node'])
        ->and(droppedReasons($parsed))->toBe(['n1-LIKES->n2' => "Invalid valid_from \"{$validFrom}\"."]);
})->with(['month 13' => '2019-13', 'day 31 of April' => '2019-04-31', 'trailing newline' => "2019\n"]);

it('keeps an edge whose valid_from is a year, a month or a day', function (string $validFrom) {
    $parsed = parseExtraction([$this->anna, $this->bjork], [proposedEdge('n1', 'LIKES', 'n2', $validFrom)]);

    expect($parsed->items[2]['proposal']['valid_from'])->toBe($validFrom)->and($parsed->dropped)->toBe([]);
})->with(['2019', '2019-02', '2020-02-29']);

it('maps a label written in another case or spacing to its ontology label', function () {
    $parsed = parseExtraction([proposedNode('n1', 'person', ['name' => 'Anna'])]);

    expect($parsed->items[0]['proposal']['label'])->toBe('Person')->and($parsed->dropped)->toBe([]);
});
