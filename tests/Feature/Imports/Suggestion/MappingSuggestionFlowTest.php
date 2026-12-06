<?php

use App\Imports\ImportBatchStatus;
use App\Imports\ImportMapping;
use App\Imports\ImportPresets;
use App\Imports\Suggestion\MappingSuggester;
use App\Imports\Suggestion\MappingSuggestionResult;
use App\Imports\Suggestion\MappingSuggestionStatus;
use App\Imports\Suggestion\SuggestImportMapping;
use App\Models\ImportBatch;
use App\Models\ImportPreset;
use App\Models\ImportRow;
use App\Models\Realm;
use App\Models\User;
use App\Realms\ActiveRealmSwitcher;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    Storage::fake('local');
    Queue::fake();
});

/**
 * A member with the role in the given realm (a fresh one by default), made active.
 */
function suggestionMember(RealmRole $role = RealmRole::Contributor, ?Realm $realm = null): User
{
    $user = User::factory()->create();
    $realm ??= Realm::factory()->create();
    app(MembershipManager::class)->add($user, $realm, $role);
    app(ActiveRealmSwitcher::class)->switch($user, $realm);

    return $user->refresh();
}

/**
 * An uploaded CSV file with the contents.
 */
function suggestionCsv(string $contents): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'suggest');
    file_put_contents($path, $contents);

    return new UploadedFile($path, 'export.csv', null, null, true);
}

/**
 * A batch of the user's realm with a stored row and the given suggestion status.
 */
function suggestionBatch(User $user, ?MappingSuggestionStatus $status, array $attributes = []): ImportBatch
{
    $batch = ImportBatch::factory()->create([
        'realm_id' => $user->active_realm_id,
        'uploader_id' => $user->id,
        'visibility' => 'shared',
        'mapping_suggestion_status' => $status,
        ...$attributes,
    ]);
    ImportRow::factory()->create(['import_batch_id' => $batch->id, 'realm_id' => $batch->realm_id, 'row_number' => 1, 'data' => ['Artist' => 'Nova']]);

    return $batch;
}

/**
 * Replace the suggester with one that answers the result.
 */
function suggesterAnswering(MappingSuggestionResult $result): void
{
    $suggester = Mockery::mock(MappingSuggester::class);
    $suggester->shouldReceive('suggest')->andReturn($result);
    app()->instance(MappingSuggester::class, $suggester);
}

it('applies a fitting preset on upload and dispatches nothing', function () {
    $user = suggestionMember();
    $seed = suggestionBatch($user, null);
    $mapping = ImportMapping::fromArray(['columns' => ['Artist' => 'Artist.name', 'Title' => 'Work.title'], 'edges' => [['type' => 'MADE', 'from' => 'Artist', 'to' => 'Work']]]);
    $preset = app(ImportPresets::class)->save($user, Realm::find($user->active_realm_id), 'Discogs', $mapping);

    $this->actingAs($user)->post('/imports', ['file' => suggestionCsv("Artist,Title,Year\nNova,Night,1999\n"), 'visibility' => 'shared'])->assertRedirect();

    $batch = ImportBatch::query()->whereKeyNot($seed->id)->firstOrFail();
    expect($batch->mapping_suggestion_status)->toBe(MappingSuggestionStatus::Recognised)
        ->and($batch->mapping_suggestion['preset_id'])->toBe($preset->id)
        ->and($batch->import_preset_id)->toBe($preset->id);
    Queue::assertNothingPushed();
});

it('applies a fitting preset after the sheet was picked', function () {
    $user = suggestionMember();
    $mapping = ImportMapping::fromArray(['columns' => ['Artist' => 'Artist.name', 'Title' => 'Work.title'], 'edges' => [['type' => 'MADE', 'from' => 'Artist', 'to' => 'Work']]]);
    $preset = app(ImportPresets::class)->save($user, Realm::find($user->active_realm_id), 'Sheet', $mapping);

    $spreadsheet = new PhpOffice\PhpSpreadsheet\Spreadsheet();
    $spreadsheet->getActiveSheet()->setTitle('Records')->fromArray([['Artist', 'Title'], ['Nova', 'Night']]);
    $spreadsheet->createSheet()->setTitle('Books')->fromArray([['Artist', 'Title'], ['Nova', 'Night']]);
    $path = tempnam(sys_get_temp_dir(), 'wb').'.xlsx';
    (new PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet))->save($path);

    $this->actingAs($user)->post('/imports', ['file' => new UploadedFile($path, 'two.xlsx', null, null, true), 'visibility' => 'shared'])->assertRedirect('/imports');
    $this->actingAs($user)->post('/imports', ['sheet' => 'Books'])->assertRedirect();

    $batch = ImportBatch::query()->firstOrFail();
    expect($batch->mapping_suggestion_status)->toBe(MappingSuggestionStatus::Recognised)
        ->and($batch->import_preset_id)->toBe($preset->id);
    Queue::assertNothingPushed();
});

it('queues a suggestion instead of failing the upload when the fitting preset names a type the ontology no longer has', function () {
    $user = suggestionMember();
    ImportPreset::factory()->create([
        'realm_id' => $user->active_realm_id,
        'creator_id' => $user->id,
        'mapping' => ['columns' => ['Artist' => 'Gone.name'], 'edges' => []],
    ]);

    $this->actingAs($user)->post('/imports', ['file' => suggestionCsv("Artist,Title\nNova,Night\n"), 'visibility' => 'shared'])->assertRedirect();

    $batch = ImportBatch::query()->firstOrFail();
    expect($batch->mapping_suggestion_status)->toBe(MappingSuggestionStatus::Queued)
        ->and($batch->import_preset_id)->toBeNull();
    Queue::assertPushed(SuggestImportMapping::class, 1);
});

it('queues exactly one suggestion job on the extraction queue when no preset fits', function () {
    $user = suggestionMember();

    $this->actingAs($user)->post('/imports', ['file' => suggestionCsv("Artist,Title\nNova,Night\n"), 'visibility' => 'shared'])->assertRedirect();

    $batch = ImportBatch::query()->firstOrFail();
    expect($batch->mapping_suggestion_status)->toBe(MappingSuggestionStatus::Queued);
    Queue::assertPushed(SuggestImportMapping::class, 1);
    Queue::assertPushed(SuggestImportMapping::class, fn (SuggestImportMapping $job) => $job->queue === 'extraction' && $job->batchId === $batch->id);
});

it('claims the batch, stores the suggestion and leaves mapping, rows and status alone', function () {
    $user = suggestionMember();
    $batch = suggestionBatch($user, MappingSuggestionStatus::Queued);
    suggesterAnswering(MappingSuggestionResult::suggested(['description' => 'Records', 'preset_id' => null]));

    (new SuggestImportMapping($batch->id))->handle(app(MappingSuggester::class));

    $fresh = $batch->fresh();
    expect($fresh->mapping_suggestion_status)->toBe(MappingSuggestionStatus::Done)
        ->and($fresh->mapping_suggestion['description'])->toBe('Records')
        ->and($fresh->mapping)->toBeNull()
        ->and($fresh->status)->toBe(ImportBatchStatus::Uploaded)
        ->and($fresh->rows()->count())->toBe(1);
});

it('stores the reason when the suggestion failed', function () {
    $user = suggestionMember();
    $batch = suggestionBatch($user, MappingSuggestionStatus::Queued);
    suggesterAnswering(MappingSuggestionResult::failed('No model'));

    (new SuggestImportMapping($batch->id))->handle(app(MappingSuggester::class));

    $fresh = $batch->fresh();
    expect($fresh->mapping_suggestion_status)->toBe(MappingSuggestionStatus::Failed)
        ->and($fresh->mapping_suggestion_reason)->toBe('No model')
        ->and($fresh->mapping_suggestion)->toBeNull();
});

it('exits when the batch is not queued', function () {
    $user = suggestionMember();
    $batch = suggestionBatch($user, MappingSuggestionStatus::Running);
    $suggester = Mockery::mock(MappingSuggester::class);
    $suggester->shouldNotReceive('suggest');

    (new SuggestImportMapping($batch->id))->handle($suggester);

    expect($batch->fresh()->mapping_suggestion_status)->toBe(MappingSuggestionStatus::Running);
});

it('marks the batch failed when the job itself fails', function () {
    $user = suggestionMember();
    $batch = suggestionBatch($user, MappingSuggestionStatus::Running);

    (new SuggestImportMapping($batch->id))->failed(new RuntimeException('Killed'));

    expect($batch->fresh()->mapping_suggestion_status)->toBe(MappingSuggestionStatus::Failed)
        ->and($batch->fresh()->mapping_suggestion_reason)->toBe('Killed');
});

it('queues a new suggestion for a writer while the batch waits for a mapping', function (ImportBatchStatus $status) {
    $user = suggestionMember();
    $batch = suggestionBatch($user, MappingSuggestionStatus::Done, ['status' => $status, 'mapping_suggestion' => ['description' => 'Old']]);

    $this->actingAs($user)->post("/imports/{$batch->id}/suggestion")->assertRedirect("/imports/{$batch->id}");

    expect($batch->fresh()->mapping_suggestion_status)->toBe(MappingSuggestionStatus::Queued);
    Queue::assertPushed(SuggestImportMapping::class, 1);
})->with([ImportBatchStatus::Uploaded, ImportBatchStatus::Review, ImportBatchStatus::Failed]);

it('dispatches again for a batch stuck at queued, but not while a run is going', function (MappingSuggestionStatus $status, int $pushed) {
    $user = suggestionMember();
    $batch = suggestionBatch($user, $status);

    $this->actingAs($user)->post("/imports/{$batch->id}/suggestion")->assertRedirect("/imports/{$batch->id}");

    Queue::assertPushed(SuggestImportMapping::class, $pushed);
})->with([
    'lost job at queued' => [MappingSuggestionStatus::Queued, 1],
    'running' => [MappingSuggestionStatus::Running, 0],
]);

it('replaces the stored suggestion when the repeated run is done', function () {
    $user = suggestionMember();
    $batch = suggestionBatch($user, MappingSuggestionStatus::Queued, ['mapping_suggestion' => ['description' => 'Old']]);
    suggesterAnswering(MappingSuggestionResult::suggested(['description' => 'New']));

    (new SuggestImportMapping($batch->id))->handle(app(MappingSuggester::class));

    expect($batch->fresh()->mapping_suggestion['description'])->toBe('New');
});

it('answers 404 to a reader, a member of another realm and a batch past proposing', function () {
    $writer = suggestionMember();
    $batch = suggestionBatch($writer, MappingSuggestionStatus::Done);
    $reader = suggestionMember(RealmRole::ReaderAll, Realm::find($writer->active_realm_id));
    $outsider = suggestionMember();

    $this->actingAs($reader)->post("/imports/{$batch->id}/suggestion")->assertNotFound();
    $this->actingAs($outsider)->post("/imports/{$batch->id}/suggestion")->assertNotFound();

    foreach ([ImportBatchStatus::Proposing, ImportBatchStatus::Writing, ImportBatchStatus::Done] as $status) {
        $batch->update(['status' => $status]);
        $this->actingAs($writer)->post("/imports/{$batch->id}/suggestion")->assertNotFound();
    }

    Queue::assertNothingPushed();
});

it('reports the suggestion status in the progress JSON', function () {
    $user = suggestionMember();
    $batch = suggestionBatch($user, MappingSuggestionStatus::Running);

    $this->actingAs($user)->getJson("/imports/{$batch->id}/progress")->assertOk()->assertJsonPath('suggestion', 'running');
});
