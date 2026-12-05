<?php

use App\Querying\Citation;
use App\Querying\CitationLedger;
use App\Querying\ToolResult;

/**
 * A tool result citing one node pair, the edge between them and one note.
 */
function ledgerResult(string $edgeOrigin = 'user'): ToolResult
{
    return ToolResult::data(
        ['any' => 'payload'],
        [
            ['id' => 'person-1', 'label' => 'Person', 'name' => 'Anna', 'origin' => 'user'],
            ['id' => 'artist-1', 'label' => 'Artist', 'name' => 'Portishead', 'origin' => 'enrichment'],
        ],
        [['id' => 'edge-1', 'type' => 'LIKES', 'from' => 'person-1', 'to' => 'artist-1', 'origin' => $edgeOrigin, 'source_note_id' => 'note-1', 'valid_from' => null, 'valid_to' => null]],
        [['id' => 'note-1', 'excerpt' => 'Anna loves Portishead.', 'created_at' => '2026-12-01T10:00:00+00:00']],
    );
}

it('keeps cited ids returned by a tool and drops the ones no tool returned', function () {
    $ledger = new CitationLedger();
    $ledger->record(ledgerResult());

    $citations = $ledger->cite(['person-1', 'invented-node'], ['edge-1', 'invented-edge'], ['note-1', 'other-realm-note']);

    expect(array_map(fn (Citation $citation): array => [$citation->kind, $citation->id], $citations))
        ->toBe([['node', 'person-1'], ['edge', 'edge-1'], ['note', 'note-1']]);
});

it('gives each citation its kind, a label and its origin', function () {
    $ledger = new CitationLedger();
    $ledger->record(ledgerResult());

    [$person, $artist, $edge, $note] = $ledger->cite(['person-1', 'artist-1'], ['edge-1'], ['note-1']);

    expect([$person->kind, $person->label, $person->origin])->toBe(['node', 'Anna', 'user'])
        ->and([$artist->kind, $artist->label, $artist->origin, $artist->type, $person->type, $note->type])->toBe(['node', 'Portishead', 'enrichment', 'Artist', 'Person', null])
        ->and([$edge->kind, $edge->label, $edge->origin])->toBe(['edge', 'Anna LIKES Portishead', 'user'])
        ->and([$note->kind, $note->label, $note->origin])->toBe(['note', 'Anna loves Portishead.', 'user']);
});

it('marks an edge with origin enrichment as enrichment', function () {
    $ledger = new CitationLedger();
    $ledger->record(ledgerResult('enrichment'));

    [$edge] = $ledger->cite([], ['edge-1'], []);

    expect($edge->origin)->toBe('enrichment')
        ->and($edge->fromEnrichment())->toBeTrue();
});

it('labels an edge by its type when its end nodes were not returned', function () {
    $ledger = new CitationLedger();
    $ledger->record(ToolResult::data([], edges: [['id' => 'edge-9', 'type' => 'KNOWS', 'from' => null, 'to' => null, 'origin' => 'user', 'source_note_id' => null, 'valid_from' => null, 'valid_to' => null]]));

    expect($ledger->cite([], ['edge-9'], [])[0]->label)->toBe('KNOWS');
});

it('cites an item once even when the model names it twice or several tools returned it', function () {
    $ledger = new CitationLedger();
    $ledger->record(ledgerResult());
    $ledger->record(ledgerResult());

    expect($ledger->cite(['person-1', ' person-1 '], [], ['note-1', 'note-1']))->toHaveCount(2);
});

it('cites nothing from an error result', function () {
    $ledger = new CitationLedger();
    $ledger->record(ToolResult::error('Node "x" not found; use find_entity to look up ids.'));

    expect($ledger->cite(['x'], [], []))->toBe([])
        ->and($ledger->isEmpty())->toBeTrue();
});
