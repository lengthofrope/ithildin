<?php

use App\Graph\GraphWriteRefused;
use App\Graph\Provenance;
use App\Notes\NoteVisibility;
use Carbon\CarbonImmutable;
use Tests\Support\RefreshesGraph;

uses(RefreshesGraph::class);

/**
 * An enrichment provenance for enrichment 21 from Discogs about release 249504 of work w-1, valid from 2026-12-02.
 */
function enrichmentProvenance(int $enrichmentId = 21): Provenance
{
    return new Provenance(
        authorId: 5,
        visibility: NoteVisibility::Shared,
        origin: 'enrichment',
        validFrom: CarbonImmutable::parse('2026-12-02T00:00:00Z'),
        enrichmentId: $enrichmentId,
        enrichmentSource: 'discogs',
        externalId: '249504',
        enrichedNodeId: 'w-1',
    );
}

it('accepts an enrichment as the one source reference', function () {
    $provenance = enrichmentProvenance();

    expect($provenance->sourceKind())->toBe('enrichment')
        ->and($provenance->sourceId())->toBe('21')
        ->and($provenance->isNoteSourced())->toBeFalse()
        ->and($provenance->isEnrichment())->toBeTrue();
});

it('refuses an enrichment next to another source reference', function () {
    new Provenance(
        authorId: 5,
        visibility: NoteVisibility::Shared,
        sourceNoteId: 'note-1',
        origin: 'enrichment',
        enrichmentId: 21,
        enrichmentSource: 'discogs',
        externalId: '249504',
        enrichedNodeId: 'w-1',
    );
})->throws(GraphWriteRefused::class);

it('refuses origin enrichment without an enrichment source', function () {
    new Provenance(authorId: 5, visibility: NoteVisibility::Shared, sourceNoteId: 'note-1', origin: 'enrichment');
})->throws(GraphWriteRefused::class);

it('refuses an enrichment source with origin user', function () {
    new Provenance(
        authorId: 5,
        visibility: NoteVisibility::Shared,
        enrichmentId: 21,
        enrichmentSource: 'discogs',
        externalId: '249504',
        enrichedNodeId: 'w-1',
    );
})->throws(GraphWriteRefused::class);

it('refuses an enrichment without its source, external id or enriched node', function (array $missing) {
    new Provenance(...[
        'authorId' => 5,
        'visibility' => NoteVisibility::Shared,
        'origin' => 'enrichment',
        'enrichmentId' => 21,
        'enrichmentSource' => 'discogs',
        'externalId' => '249504',
        'enrichedNodeId' => 'w-1',
        ...$missing,
    ]);
})->with([
    'source' => [['enrichmentSource' => null]],
    'external id' => [['externalId' => null]],
    'enriched node' => [['enrichedNodeId' => null]],
])->throws(GraphWriteRefused::class);

it('refuses enrichment details on a write that is no enrichment', function () {
    new Provenance(authorId: 5, visibility: NoteVisibility::Shared, sourceNoteId: 'note-1', enrichmentSource: 'discogs');
})->throws(GraphWriteRefused::class);

it('adds the enrichment references to the edge properties', function () {
    expect(enrichmentProvenance()->edgeProperties())->toMatchArray([
        'enrichment_id' => 21,
        'enrichment_source' => 'discogs',
        'external_id' => '249504',
        'enriched_node_id' => 'w-1',
        'origin' => 'enrichment',
    ])->not->toHaveKey('source_note_id');
});
