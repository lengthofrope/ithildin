<?php

use App\Imports\ImportBatches;
use App\Imports\ImportBatchStatus;
use App\Imports\ImportReview;
use App\Imports\ImportRowStatus;
use App\Imports\ProposeImportBatch;
use App\Models\ImportBatch;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

/**
 * Write a generated Discogs-style export of the given number of rows, by 250 artists, to a temp file and return its path.
 */
function largeImportFixture(int $rows): string
{
    $path = tempnam(sys_get_temp_dir(), 'large');
    $handle = fopen($path, 'w');
    fputcsv($handle, ['Artist', 'Title', 'Released', 'release_id'], escape: '');

    for ($i = 1; $i <= $rows; $i++) {
        fputcsv($handle, ['Artist '.($i % 250), 'Album '.$i, (string) (1950 + $i % 70), (string) (500000 + $i)], escape: '');
    }

    fclose($handle);

    return $path;
}

it('proposes and writes a 5,000-row export through the queued jobs with processed rows reaching the total', function () {
    Storage::fake('local');
    $admin = User::factory()->create();
    $realm = Realm::factory()->create();
    app(MembershipManager::class)->add($admin, $realm, RealmRole::RealmAdmin);
    $batch = app(ImportBatches::class)->upload($admin, $realm, new UploadedFile(largeImportFixture(5000), 'large.csv', null, null, true), NoteVisibility::Shared);
    $progress = [];
    ImportBatch::updated(function (ImportBatch $updated) use (&$progress) {
        if ($updated->wasChanged('processed_rows')) {
            $progress[] = [$updated->status->value, $updated->processed_rows];
        }
    });

    ProposeImportBatch::dispatch($batch->id, [
        'columns' => ['Artist' => 'Artist.name', 'Title' => 'Work.title', 'Released' => 'Work.year', 'release_id' => 'Work.external_ids.discogs'],
        'edges' => [['type' => 'MADE', 'from' => 'Artist', 'to' => 'Work']],
    ]);
    $proposed = $batch->fresh()->only(['status', 'processed_rows', 'counts']);
    app(ImportReview::class)->approve($admin, $batch->fresh());

    $batch->refresh();
    $writing = array_values(array_filter($progress, fn (array $step) => $step[0] === ImportBatchStatus::Writing->value));

    expect($proposed['status'])->toBe(ImportBatchStatus::Review)
        ->and($proposed['processed_rows'])->toBe(5000)
        ->and($proposed['counts'])->toBe(['new' => 5250, 'matched' => 0, 'conflict' => 0, 'duplicate' => 0, 'skipped' => 0])
        ->and($batch->status)->toBe(ImportBatchStatus::Done)
        ->and($batch->processed_rows)->toBe($batch->total_rows)
        ->and($batch->total_rows)->toBe(5000)
        ->and(count($writing))->toBeGreaterThan(2)
        ->and(end($writing)[1])->toBe(5000)
        ->and($batch->rows()->where('status', ImportRowStatus::Written->value)->count())->toBe(5000)
        ->and($this->graph()->run('MATCH (:Artist)-[r:MADE {import_batch_id: $batchId}]->(:Work) RETURN count(r) AS c', ['batchId' => $batch->id])->first()->get('c'))->toBe(5000)
        ->and($this->graph()->run('MATCH (a:Artist) RETURN count(a) AS c')->first()->get('c'))->toBe(250);
});
