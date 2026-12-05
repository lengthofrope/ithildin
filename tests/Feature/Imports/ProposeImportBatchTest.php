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

it('leaves a batch alone that another job is already proposing', function () {
    $batch = jobBatch('discogs-collection.csv', $this->realm, $this->user);
    $counts = ['new' => 3, 'matched' => 0, 'conflict' => 0, 'duplicate' => 0, 'skipped' => 0];
    $batch->update(['status' => ImportBatchStatus::Proposing, 'processed_rows' => 7, 'counts' => $counts]);

    ProposeImportBatch::dispatch($batch->id, jobMapping());

    expect($batch->fresh()->status)->toBe(ImportBatchStatus::Proposing)
        ->and($batch->fresh()->processed_rows)->toBe(7)
        ->and($batch->fresh()->counts)->toBe($counts)
        ->and($batch->rows()->whereNotNull('proposal')->count())->toBe(0);
});

it('gives the Discogs summary with the two Nova artists of the realm as one conflict', function () {
    $this->graph()->run(
        "CREATE (:Artist {id: 'nova-synth', realm_id: \$realmId, name: 'Nova'}), (:Artist {id: 'nova-jazz', realm_id: \$realmId, name: 'Nova', aliases: ['Nova Quartet']}), (:Work {id: 'album-one', realm_id: \$realmId, title: 'Album One (remaster)', external_ids: ['discogs:100001']}), (:Artist {id: 'nova-other-realm', realm_id: \$otherRealmId, name: 'Nova'})",
        ['realmId' => $this->realm->id, 'otherRealmId' => $this->realm->id + 1],
    );
    $this->mentionBareNodes();
    $batch = jobBatch('discogs-collection.csv', $this->realm, $this->user);

    ProposeImportBatch::dispatch($batch->id, jobMapping());

    $novaRows = $batch->rows()->get()->filter(fn ($row) => $row->data['Artist'] === 'Nova');
    $novas = $novaRows->map(fn ($row) => collect($row->proposal['nodes'])->firstWhere('label', 'Artist'));
    $albumOne = collect($batch->rows()->where('row_number', 2)->first()->proposal['nodes'])->firstWhere('label', 'Work');

    expect($batch->fresh()->counts)->toBe(['new' => 49, 'matched' => 1, 'conflict' => 1, 'duplicate' => 0, 'skipped' => 1])
        ->and($novaRows)->toHaveCount(2)
        ->and($novas->pluck('id')->unique())->toHaveCount(1)
        ->and($novas->first()['match'])->toBe('conflict')
        ->and(array_column($novas->first()['candidates'], 'id'))->toBe(['nova-jazz', 'nova-synth'])
        ->and($albumOne)->toMatchArray(['id' => 'album-one', 'match' => 'matched']);
});

it('counts a claim in the proposal run of the batch', function () {
    $batch = jobBatch('discogs-collection.csv', $this->realm, $this->user);

    ProposeImportBatch::dispatch($batch->id, jobMapping());
    expect($batch->fresh()->proposal_run)->toBe(1);

    ProposeImportBatch::dispatch($batch->id, jobMapping());
    expect($batch->fresh()->proposal_run)->toBe(2);
});

it('does not count a refused claim in the proposal run', function () {
    $batch = jobBatch('discogs-collection.csv', $this->realm, $this->user);
    $batch->update(['status' => ImportBatchStatus::Proposing, 'proposal_run' => 3]);

    ProposeImportBatch::dispatch($batch->id, jobMapping());

    expect($batch->fresh()->proposal_run)->toBe(3);
});

it('saves the validated mapping on the batch it proposes', function () {
    $batch = jobBatch('discogs-collection.csv', $this->realm, $this->user);

    ProposeImportBatch::dispatch($batch->id, jobMapping());

    expect($batch->fresh()->mapping['columns'])->toBe(jobMapping()['columns']);
});
