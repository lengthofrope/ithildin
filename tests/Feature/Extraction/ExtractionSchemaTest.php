<?php

use App\Extraction\ExtractionSchema;

/**
 * A response that satisfies the schema: one new person, one candidate artist, one edge and one proposed type.
 *
 * @return array<string, mixed>
 */
function validExtractionResponse(): array
{
    return [
        'nodes' => [
            ['key' => 'n1', 'id' => null, 'label' => 'Person', 'properties' => ['name' => 'Anna']],
            ['key' => 'n2', 'id' => 'artist-1', 'label' => 'Artist', 'properties' => ['name' => 'Björk', 'aliases' => ['Bjork']]],
        ],
        'edges' => [
            ['from' => 'n1', 'type' => 'LIKES', 'to' => 'n2', 'valid_from' => '2024-05', 'confidence' => 0.9],
        ],
        'new_types' => [
            ['kind' => 'relationship', 'name' => 'COLLECTS', 'description' => 'A person collects something'],
        ],
    ];
}

it('exposes a JSON schema with nodes, edges and new types for the format of the chat call', function () {
    $schema = app(ExtractionSchema::class)->schema();

    expect($schema['type'])->toBe('object')
        ->and($schema['required'])->toEqualCanonicalizing(['nodes', 'edges', 'new_types'])
        ->and($schema['properties']['nodes']['items']['required'])->toEqualCanonicalizing(['key', 'label', 'properties'])
        ->and($schema['properties']['nodes']['items']['properties'])->toHaveKey('id')
        ->and($schema['properties']['edges']['items']['required'])->toEqualCanonicalizing(['from', 'type', 'to', 'confidence'])
        ->and($schema['properties']['edges']['items']['properties'])->toHaveKey('valid_from')
        ->and($schema['properties']['new_types']['items']['properties']['kind']['enum'])->toBe(['label', 'relationship']);
});

it('accepts a response that follows the schema', function () {
    expect(app(ExtractionSchema::class)->validate(validExtractionResponse()))->toBe([]);
});

it('accepts an empty proposal', function () {
    expect(app(ExtractionSchema::class)->validate(['nodes' => [], 'edges' => [], 'new_types' => []]))->toBe([]);
});

it('names the path of every violation', function (Closure $break, string $error) {
    $response = validExtractionResponse();
    $break($response);

    expect(app(ExtractionSchema::class)->validate($response))->toContain($error);
})->with([
    'missing edges' => [function (array &$r) { unset($r['edges']); }, '$: missing required property "edges"'],
    'nodes not a list' => [function (array &$r) { $r['nodes'] = 'Anna'; }, '$.nodes: must be of type array'],
    'node without label' => [function (array &$r) { unset($r['nodes'][0]['label']); }, '$.nodes[0]: missing required property "label"'],
    'empty node key' => [function (array &$r) { $r['nodes'][1]['key'] = ''; }, '$.nodes[1].key: must not be empty'],
    'numeric id' => [function (array &$r) { $r['nodes'][0]['id'] = 7; }, '$.nodes[0].id: must be of type string or null'],
    'property object' => [function (array &$r) { $r['nodes'][0]['properties']['name'] = ['first' => 'Anna']; }, '$.nodes[0].properties.name: must be of type string, number or array'],
    'alias not a string' => [function (array &$r) { $r['nodes'][1]['properties']['aliases'] = [3]; }, '$.nodes[1].properties.aliases[0]: must be of type string'],
    'confidence as text' => [function (array &$r) { $r['edges'][0]['confidence'] = 'high'; }, '$.edges[0].confidence: must be of type number'],
    'confidence above one' => [function (array &$r) { $r['edges'][0]['confidence'] = 1.5; }, '$.edges[0].confidence: must be at most 1'],
    'confidence below zero' => [function (array &$r) { $r['edges'][0]['confidence'] = -0.1; }, '$.edges[0].confidence: must be at least 0'],
    'valid_from not a date' => [function (array &$r) { $r['edges'][0]['valid_from'] = 'last summer'; }, '$.edges[0].valid_from: must match ^\d{4}(-\d{2}(-\d{2})?)?$'],
    'unknown new type kind' => [function (array &$r) { $r['new_types'][0]['kind'] = 'property'; }, '$.new_types[0].kind: must be one of label, relationship'],
    'edge as a list' => [function (array &$r) { $r['edges'][0] = ['n1', 'LIKES', 'n2']; }, '$.edges[0]: must be of type object'],
]);

it('refuses a response that is not an object', function () {
    expect(app(ExtractionSchema::class)->validate('nodes'))->toBe(['$: must be of type object']);
});
