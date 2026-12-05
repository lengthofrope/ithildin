<?php

use App\Extraction\ExtractionItemStatus;
use App\Extraction\ExtractionStatus;
use App\Extraction\OntologyTypeProposalStatus;
use App\Models\Extraction;
use App\Models\ExtractionItem;
use App\Models\Note;
use App\Models\OntologyTypeProposal;
use App\Models\Realm;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('relates an extraction to its note, realm and items and casts its status', function () {
    $note = Note::factory()->create();
    $extraction = Extraction::create([
        'note_id' => $note->id,
        'realm_id' => $note->realm_id,
        'status' => ExtractionStatus::Proposed,
        'report' => ['dropped' => [['reason' => 'unknown label']]],
    ]);
    ExtractionItem::create([
        'extraction_id' => $extraction->id,
        'realm_id' => $note->realm_id,
        'kind' => 'node',
        'key' => 'n1',
        'proposal' => ['label' => 'Person'],
        'status' => ExtractionItemStatus::Proposed,
    ]);

    $fresh = Extraction::query()->find($extraction->id);

    expect($fresh->status)->toBe(ExtractionStatus::Proposed)
        ->and($fresh->report['dropped'][0]['reason'])->toBe('unknown label')
        ->and($fresh->note->is($note))->toBeTrue()
        ->and($fresh->realm->is($note->realm))->toBeTrue()
        ->and($fresh->items)->toHaveCount(1);
});

it('casts item JSON and status and relates the item to its extraction and realm', function () {
    $note = Note::factory()->create();
    $extraction = Extraction::create([
        'note_id' => $note->id,
        'realm_id' => $note->realm_id,
        'status' => ExtractionStatus::Queued,
    ]);
    $item = ExtractionItem::create([
        'extraction_id' => $extraction->id,
        'realm_id' => $note->realm_id,
        'kind' => 'edge',
        'key' => 'e1',
        'proposal' => ['type' => 'LIKES'],
        'edited' => ['type' => 'LOVES'],
        'suggested_match' => ['id' => 'abc'],
        'confidence' => 0.85,
        'status' => ExtractionItemStatus::WaitingType,
        'decided_at' => now(),
    ]);

    $fresh = ExtractionItem::query()->find($item->id);

    expect($fresh->status)->toBe(ExtractionItemStatus::WaitingType)
        ->and($fresh->proposal)->toBe(['type' => 'LIKES'])
        ->and($fresh->edited)->toBe(['type' => 'LOVES'])
        ->and($fresh->suggested_match)->toBe(['id' => 'abc'])
        ->and($fresh->duplicate_of_existing)->toBeFalse()
        ->and($fresh->decided_at)->not->toBeNull()
        ->and($fresh->extraction->is($extraction))->toBeTrue()
        ->and($fresh->realm->is($note->realm))->toBeTrue();
});

it('relates an ontology type proposal to its realm and first extraction', function () {
    $note = Note::factory()->create();
    $extraction = Extraction::create([
        'note_id' => $note->id,
        'realm_id' => $note->realm_id,
        'status' => ExtractionStatus::Proposed,
    ]);
    $proposal = OntologyTypeProposal::create([
        'realm_id' => $note->realm_id,
        'kind' => 'label',
        'name' => 'Instrument',
        'status' => OntologyTypeProposalStatus::Proposed,
        'extraction_id' => $extraction->id,
    ]);

    $fresh = OntologyTypeProposal::query()->find($proposal->id);

    expect($fresh->status)->toBe(OntologyTypeProposalStatus::Proposed)
        ->and($fresh->realm)->toBeInstanceOf(Realm::class)
        ->and($fresh->extraction->is($extraction))->toBeTrue();
});
