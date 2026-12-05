<?php

use App\Extraction\ExtractionParser;
use App\Extraction\ExtractionPrompt;
use App\Extraction\ExtractionSchema;
use App\Extraction\ParsedExtraction;
use App\Models\Note;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Parse a response of Bas and Utrecht with the one given edge between them.
 *
 * @param array<string, mixed> $edge the edge fields besides from, type and to
 */
function parseTemporalEdge(array $edge, string $type = 'LIVES_IN'): ParsedExtraction
{
    return app(ExtractionParser::class)->parse([
        'nodes' => [
            ['key' => 'n1', 'id' => null, 'label' => 'Person', 'properties' => ['name' => 'Bas']],
            ['key' => 'n2', 'id' => null, 'label' => 'Place', 'properties' => ['name' => 'Utrecht']],
        ],
        'edges' => [['from' => 'n1', 'type' => $type, 'to' => 'n2', 'confidence' => 0.9, ...$edge]],
        'new_types' => [],
    ], []);
}

/**
 * A schema-valid response with one edge carrying the given extra fields.
 *
 * @param array<string, mixed> $edge
 * @return array<string, mixed>
 */
function temporalResponse(array $edge): array
{
    return [
        'nodes' => [
            ['key' => 'n1', 'id' => null, 'label' => 'Person', 'properties' => ['name' => 'Bas']],
            ['key' => 'n2', 'id' => null, 'label' => 'Place', 'properties' => ['name' => 'Utrecht']],
        ],
        'edges' => [['from' => 'n1', 'type' => 'LIVES_IN', 'to' => 'n2', 'confidence' => 0.9, ...$edge]],
        'new_types' => [],
    ];
}

it('declares ended and valid_to on edges in the schema', function () {
    $edge = app(ExtractionSchema::class)->schema()['properties']['edges']['items'];

    expect($edge['properties']['ended']['type'])->toBe('boolean')
        ->and($edge['properties']['valid_to']['type'])->toBe(['string', 'null'])
        ->and($edge['required'])->toEqualCanonicalizing(['from', 'type', 'to', 'confidence']);
});

it('accepts an edge that ended at a date', function () {
    expect(app(ExtractionSchema::class)->validate(temporalResponse(['ended' => true, 'valid_to' => '2024-06'])))->toBe([]);
});

it('names an ended flag or valid_to of the wrong form', function (array $edge, string $error) {
    expect(app(ExtractionSchema::class)->validate(temporalResponse($edge)))->toContain($error);
})->with([
    'ended as text' => [['ended' => 'yes'], '$.edges[0].ended: must be of type boolean'],
    'valid_to as number' => [['valid_to' => 2024], '$.edges[0].valid_to: must be of type string or null'],
    'valid_to as words' => [['valid_to' => 'last year'], '$.edges[0].valid_to: must match '.ExtractionSchema::VALID_FROM_PATTERN],
]);

it('keeps ended and valid_to on the proposed edge', function () {
    $parsed = parseTemporalEdge(['valid_from' => '2019', 'ended' => true, 'valid_to' => '2024-06-30']);

    expect($parsed->dropped)->toBe([])
        ->and($parsed->items[2]['proposal'])->toBe(['from' => 'n1', 'type' => 'LIVES_IN', 'to' => 'n2', 'valid_from' => '2019', 'ended' => true, 'valid_to' => '2024-06-30']);
});

it('leaves ended and valid_to out of an edge that neither ended nor has an end', function () {
    $parsed = parseTemporalEdge(['valid_from' => null, 'ended' => false, 'valid_to' => null]);

    expect($parsed->items[2]['proposal'])->toBe(['from' => 'n1', 'type' => 'LIVES_IN', 'to' => 'n2', 'valid_from' => null]);
});

it('drops an edge whose valid_to is not a real date', function (string $validTo) {
    $parsed = parseTemporalEdge(['valid_to' => $validTo]);

    expect(array_column($parsed->items, 'kind'))->toBe(['node', 'node'])
        ->and(array_column($parsed->dropped, 'reason', 'key'))->toBe(['n1-LIVES_IN->n2' => "Invalid valid_to \"{$validTo}\"."]);
})->with(['2024-02-30', '2024-13', 'soon']);

it('drops an edge whose valid_to does not lie after its valid_from', function (string $validFrom, string $validTo) {
    $parsed = parseTemporalEdge(['valid_from' => $validFrom, 'valid_to' => $validTo]);

    expect(array_column($parsed->dropped, 'reason', 'key'))->toBe(['n1-LIVES_IN->n2' => "valid_to \"{$validTo}\" does not lie after valid_from \"{$validFrom}\"."]);
})->with([
    'same year' => ['2020', '2020'],
    'earlier' => ['2020-05', '2019-12-31'],
]);

it('explains ended, valid_to and the single types in the prompt', function () {
    $note = Note::factory()->create(['author_id' => User::factory()->create()->id, 'text' => 'I moved to Utrecht.']);
    $system = app(ExtractionPrompt::class)->messages($note, [])[0]['content'];

    expect($system)->toContain('"ended"')
        ->toContain('"valid_to"')
        ->toContain('- LIVES_IN: Person -> Place (one at a time)')
        ->toContain('- PARTNER_OF: Person -> Person (one at a time)')
        ->not->toContain('- LIKES: Person -> Work | Artist | Activity | Place | Organization | Genre | Collection | Event (one at a time)');
});
