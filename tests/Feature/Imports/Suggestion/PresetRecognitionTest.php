<?php

use App\Imports\ImportBatchStatus;
use App\Imports\Suggestion\MappingSuggestionStatus;
use App\Imports\Suggestion\PresetRecognition;
use App\Models\ImportBatch;
use App\Models\ImportPreset;
use App\Models\ImportRow;
use App\Models\Realm;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

/**
 * Create a batch whose first stored row has the given headers.
 *
 * @param list<string> $headers
 */
function batchWithHeaders(Realm $realm, array $headers): ImportBatch
{
    $batch = ImportBatch::factory()->create(['realm_id' => $realm->id]);
    ImportRow::factory()->create([
        'import_batch_id' => $batch->id,
        'realm_id' => $realm->id,
        'row_number' => 1,
        'data' => array_fill_keys($headers, 'x'),
    ]);

    return $batch;
}

/**
 * Create a preset of the realm that maps the given headers.
 *
 * @param list<string> $headers
 */
function presetMapping(Realm $realm, string $name, array $headers, ?Carbon $createdAt = null): ImportPreset
{
    return ImportPreset::factory()->create([
        'realm_id' => $realm->id,
        'name' => $name,
        'mapping' => ['columns' => array_fill_keys($headers, 'Work.title')],
        'created_at' => $createdAt ?? now(),
    ]);
}

it('stores a suggestion with its status on a batch', function () {
    $batch = ImportBatch::factory()->create();
    $batch->update([
        'mapping_suggestion' => ['description' => 'A collection'],
        'mapping_suggestion_status' => MappingSuggestionStatus::Done,
        'mapping_suggestion_reason' => 'because',
    ]);

    $fresh = $batch->fresh();

    expect($fresh->mapping_suggestion)->toBe(['description' => 'A collection'])
        ->and($fresh->mapping_suggestion_status)->toBe(MappingSuggestionStatus::Done)
        ->and($fresh->mapping_suggestion_reason)->toBe('because')
        ->and($fresh->status)->toBe(ImportBatchStatus::Uploaded);
});

it('recognises the preset whose headers all occur in the file', function () {
    $realm = Realm::factory()->create();
    $preset = presetMapping($realm, 'Discogs', ['Artist', 'Title']);

    $found = app(PresetRecognition::class)->for(batchWithHeaders($realm, ['Artist', 'Title', 'Year']));

    expect($found?->id)->toBe($preset->id);
});

it('prefers the preset mapping the most headers, then the newest', function () {
    $realm = Realm::factory()->create();
    presetMapping($realm, 'Small', ['Artist']);
    $wide = presetMapping($realm, 'Wide', ['Artist', 'Title'], now()->subDay());
    $batch = batchWithHeaders($realm, ['Artist', 'Title']);

    expect(app(PresetRecognition::class)->for($batch)?->id)->toBe($wide->id);

    $newer = presetMapping($realm, 'Wide newer', ['Artist', 'Title'], now());

    expect(app(PresetRecognition::class)->for($batch)?->id)->toBe($newer->id);
});

it('does not recognise a preset with a header the file lacks', function () {
    $realm = Realm::factory()->create();
    presetMapping($realm, 'Needs label', ['Artist', 'Title', 'Label']);

    expect(app(PresetRecognition::class)->for(batchWithHeaders($realm, ['Artist', 'Title'])))->toBeNull();
});

it('never returns a preset of another realm', function () {
    $realm = Realm::factory()->create();
    presetMapping(Realm::factory()->create(), 'Elsewhere', ['Artist']);

    expect(app(PresetRecognition::class)->for(batchWithHeaders($realm, ['Artist'])))->toBeNull();
});
