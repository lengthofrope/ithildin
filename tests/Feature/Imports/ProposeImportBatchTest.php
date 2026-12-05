<?php

use App\Imports\ImportBatches;
use App\Imports\ImportBatchStatus;
use App\Imports\ImportProposer;
use App\Imports\ProposeImportBatch;
use App\Models\ImportBatch;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    Storage::fake('local');
    $this->user = User::factory()->create();
    $this->realm = Realm::factory()->create();
    app(MembershipManager::class)->add($this->user, $this->realm, RealmRole::Contributor);
});

/**
 * Upload a fixture of the imports folder as a batch of the realm.
 */
function jobBatch(string $fixture, Realm $realm, User $user): ImportBatch
{
    $source = base_path('tests/Fixtures/imports/'.$fixture);

    return app(ImportBatches::class)->upload($user, $realm, new UploadedFile($source, $fixture, null, null, true), NoteVisibility::Shared);
}

/**
 * The Discogs mapping: artist made work, identified by release id, part of the vinyl collection.
 *
 * @return array<string, mixed>
 */
function jobMapping(): array
{
    return [
        'columns' => ['Artist' => 'Artist.name', 'Title' => 'Work.title', 'Released' => 'Work.year', 'release_id' => 'Work.external_ids.discogs'],
        'edges' => [['type' => 'MADE', 'from' => 'Artist', 'to' => 'Work']],
        'constants' => [['type' => 'PART_OF', 'from' => 'Work', 'to' => ['label' => 'Collection', 'name' => 'Vinyl collection']]],
    ];
}

it('is a queued job', function () {
    expect(new ProposeImportBatch(1, jobMapping()))->toBeInstanceOf(ShouldQueue::class);
});

it('proposes the rows and leaves the batch in review with its counts', function () {
    $batch = jobBatch('discogs-collection.csv', $this->realm, $this->user);

    ProposeImportBatch::dispatch($batch->id, jobMapping());

    $batch->refresh();

    expect($batch->status)->toBe(ImportBatchStatus::Review)
        ->and($batch->processed_rows)->toBe(40)
        ->and($batch->error)->toBeNull()
        ->and($batch->counts)->toBe(['new' => 51, 'matched' => 0, 'conflict' => 0, 'duplicate' => 0, 'skipped' => 1]);
});

it('updates the processed rows as it goes', function () {
    app()->when(ImportProposer::class)->needs('$chunkSize')->give(15);
    $batch = jobBatch('discogs-collection.csv', $this->realm, $this->user);
    $seen = [];
    ImportBatch::updated(function (ImportBatch $updated) use (&$seen) {
        if ($updated->wasChanged('processed_rows')) {
            $seen[] = $updated->processed_rows;
        }
    });

    ProposeImportBatch::dispatch($batch->id, jobMapping());

    expect($seen)->toBe([15, 30, 40]);
});

it('marks the batch failed with the error when proposing fails', function () {
    $batch = jobBatch('discogs-collection.csv', $this->realm, $this->user);

    expect(fn () => ProposeImportBatch::dispatch($batch->id, ['columns' => ['Artist' => 'Band.name']]))->toThrow(Exception::class);

    $batch->refresh();

    expect($batch->status)->toBe(ImportBatchStatus::Failed)
        ->and($batch->error)->toContain('Band');
});

it('proposes a failed batch again and clears its error', function () {
    $batch = jobBatch('discogs-collection.csv', $this->realm, $this->user);
    $batch->update(['status' => ImportBatchStatus::Failed, 'error' => 'Earlier failure', 'processed_rows' => 12]);

    ProposeImportBatch::dispatch($batch->id, jobMapping());

    expect($batch->fresh()->status)->toBe(ImportBatchStatus::Review)
        ->and($batch->fresh()->error)->toBeNull();
});

it('leaves a batch alone that is being written, done or undone', function (ImportBatchStatus $status) {
    $batch = jobBatch('discogs-collection.csv', $this->realm, $this->user);
    $batch->update(['status' => $status]);

    ProposeImportBatch::dispatch($batch->id, jobMapping());

    expect($batch->fresh()->status)->toBe($status)
        ->and($batch->fresh()->processed_rows)->toBe(0)
        ->and($batch->rows()->whereNotNull('proposal')->count())->toBe(0);
})->with([ImportBatchStatus::Writing, ImportBatchStatus::Done, ImportBatchStatus::Undone]);
