<?php

use App\Extraction\ExtractionItemStatus;
use App\Extraction\ExtractionMetrics;
use App\Extraction\ExtractionStatus;
use App\Models\Extraction;
use App\Models\ImportBatch;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->realm = Realm::factory()->create();
    $this->user = User::factory()->create();
    app(MembershipManager::class)->add($this->user, $this->realm, RealmRole::Contributor);
});

/**
 * A reviewed extraction of a new note with one item per status given as [status, edited, duplicate].
 */
function metricsExtraction(Realm $realm, User $author, array $items, ?int $batchId = null, NoteVisibility $visibility = NoteVisibility::Shared, ExtractionStatus $status = ExtractionStatus::Reviewed): Extraction
{
    $note = Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $author->id, 'visibility' => $visibility, 'import_batch_id' => $batchId]);
    $extraction = Extraction::create(['note_id' => $note->id, 'realm_id' => $realm->id, 'status' => $status]);

    foreach ($items as $index => [$itemStatus, $edited, $duplicate]) {
        $extraction->items()->create([
            'realm_id' => $realm->id, 'kind' => 'node', 'key' => 'k'.$index, 'proposal' => ['label' => 'Person', 'properties' => ['name' => 'N']],
            'status' => $itemStatus, 'edited' => $edited, 'duplicate_of_existing' => $duplicate,
        ]);
    }

    return $extraction;
}

it('shares the items approved without edits over the approved and rejected ones', function () {
    metricsExtraction($this->realm, $this->user, [
        [ExtractionItemStatus::Approved, null, false],
        [ExtractionItemStatus::Approved, ['label' => 'Artist'], false],
        [ExtractionItemStatus::Rejected, null, false],
        [ExtractionItemStatus::Dropped, null, false],
        [ExtractionItemStatus::Approved, null, true],
    ]);

    $metrics = app(ExtractionMetrics::class)->forRealm($this->user, $this->realm);

    expect($metrics->reviewedNotes)->toBe(1)
        ->and($metrics->decidedItems)->toBe(4)
        ->and($metrics->approvedWithoutEdits)->toBe(2)
        ->and($metrics->share())->toBe(0.5)
        ->and($metrics->duplicates)->toBe(1);
});

it('has no share when nothing was decided', function () {
    $metrics = app(ExtractionMetrics::class)->forRealm($this->user, $this->realm);

    expect($metrics->share())->toBeNull()->and($metrics->duplicates)->toBe(0);
});

it('looks only at the last 50 reviewed notes and ignores open or superseded extractions', function () {
    foreach (range(1, 50) as $i) {
        metricsExtraction($this->realm, $this->user, [[ExtractionItemStatus::Approved, null, false]]);
    }
    metricsExtraction($this->realm, $this->user, [[ExtractionItemStatus::Rejected, null, true]]);
    metricsExtraction($this->realm, $this->user, [[ExtractionItemStatus::Rejected, null, true]], status: ExtractionStatus::Proposed);
    metricsExtraction($this->realm, $this->user, [[ExtractionItemStatus::Rejected, null, true]], status: ExtractionStatus::Superseded);

    $metrics = app(ExtractionMetrics::class)->forRealm($this->user, $this->realm);

    expect($metrics->reviewedNotes)->toBe(50)
        ->and($metrics->decidedItems)->toBe(50)
        ->and($metrics->approvedWithoutEdits)->toBe(49)
        ->and($metrics->duplicates)->toBe(1);
});

it('counts a re-extracted note once, by its newest reviewed extraction', function () {
    $batch = ImportBatch::factory()->create(['realm_id' => $this->realm->id, 'kind' => 'word']);
    $first = metricsExtraction($this->realm, $this->user, [[ExtractionItemStatus::Rejected, null, true]], $batch->id);
    $again = Extraction::create(['note_id' => $first->note_id, 'realm_id' => $this->realm->id, 'status' => ExtractionStatus::Reviewed]);
    $again->items()->create([
        'realm_id' => $this->realm->id, 'kind' => 'node', 'key' => 'k0', 'proposal' => ['label' => 'Person', 'properties' => ['name' => 'N']],
        'status' => ExtractionItemStatus::Approved, 'edited' => null, 'duplicate_of_existing' => false,
    ]);

    $realm = app(ExtractionMetrics::class)->forRealm($this->user, $this->realm);
    $perBatch = app(ExtractionMetrics::class)->forBatch($this->user, $batch);

    foreach ([$realm, $perBatch] as $metrics) {
        expect($metrics->reviewedNotes)->toBe(1)
            ->and($metrics->decidedItems)->toBe(1)
            ->and($metrics->approvedWithoutEdits)->toBe(1)
            ->and($metrics->duplicates)->toBe(0);
    }
});

it('keeps other realms and notes the user may not see out of the realm figures', function () {
    $other = User::factory()->create();
    app(MembershipManager::class)->add($other, $this->realm, RealmRole::Contributor);
    metricsExtraction($this->realm, $other, [[ExtractionItemStatus::Approved, null, true]], visibility: NoteVisibility::Private);
    $elsewhere = Realm::factory()->create();
    metricsExtraction($elsewhere, $this->user, [[ExtractionItemStatus::Approved, null, true]]);

    $metrics = app(ExtractionMetrics::class)->forRealm($this->user, $this->realm);

    expect($metrics->reviewedNotes)->toBe(0)->and($metrics->duplicates)->toBe(0);
});

it('keeps a private note of the batch the user may not see out of the batch figures', function () {
    $other = User::factory()->create();
    app(MembershipManager::class)->add($other, $this->realm, RealmRole::Contributor);
    $batch = ImportBatch::factory()->create(['realm_id' => $this->realm->id, 'kind' => 'word']);
    metricsExtraction($this->realm, $this->user, [[ExtractionItemStatus::Approved, null, false]], $batch->id);
    metricsExtraction($this->realm, $other, [[ExtractionItemStatus::Approved, null, true]], $batch->id, NoteVisibility::Private);

    $metrics = app(ExtractionMetrics::class)->forBatch($this->user, $batch);

    expect($metrics->reviewedNotes)->toBe(1)->and($metrics->duplicates)->toBe(0);
});

it('measures one Word batch only', function () {
    $batch = ImportBatch::factory()->create(['realm_id' => $this->realm->id, 'kind' => 'word']);
    $otherBatch = ImportBatch::factory()->create(['realm_id' => $this->realm->id, 'kind' => 'word']);
    metricsExtraction($this->realm, $this->user, [[ExtractionItemStatus::Approved, null, false], [ExtractionItemStatus::Approved, ['x' => 1], true]], $batch->id);
    metricsExtraction($this->realm, $this->user, [[ExtractionItemStatus::Rejected, null, true]], $otherBatch->id);

    $metrics = app(ExtractionMetrics::class)->forBatch($this->user, $batch);

    expect($metrics->reviewedNotes)->toBe(1)
        ->and($metrics->decidedItems)->toBe(2)
        ->and($metrics->approvedWithoutEdits)->toBe(1)
        ->and($metrics->duplicates)->toBe(1);
});

it('shows the metrics on the review list', function () {
    metricsExtraction($this->realm, $this->user, [[ExtractionItemStatus::Approved, null, false], [ExtractionItemStatus::Rejected, null, true]]);
    app(\App\Realms\ActiveRealmSwitcher::class)->switch($this->user, $this->realm);

    $this->actingAs($this->user->refresh())->get(route('review.index'))
        ->assertOk()->assertSeeText('50% approved without edits')->assertSeeText('1 duplicate');
});

it('shows the metrics on the Word batch page', function () {
    $batch = ImportBatch::factory()->create(['realm_id' => $this->realm->id, 'kind' => 'word', 'uploader_id' => $this->user->id, 'visibility' => 'shared']);
    metricsExtraction($this->realm, $this->user, [[ExtractionItemStatus::Approved, null, false]], $batch->id);

    $this->actingAs($this->user)->get(route('imports.word.show', $batch))
        ->assertOk()->assertSeeText('100% approved without edits')->assertSeeText('0 duplicates');
});
