<?php

use App\Imports\ImportBatches;
use App\Imports\ImportBatchStatus;
use App\Imports\ImportDecision;
use App\Imports\ImportMapping;
use App\Imports\ImportProposer;
use App\Imports\ImportReview;
use App\Imports\ImportReviewRefused;
use App\Imports\ImportRowWrites;
use App\Imports\WriteImportBatch;
use App\Models\ImportBatch;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    Storage::fake('local');
    $this->admin = User::factory()->create();
    $this->realm = Realm::factory()->create();
    app(MembershipManager::class)->add($this->admin, $this->realm, RealmRole::RealmAdmin);
});

/**
 * Upload the CSV contents into the realm and propose it with the record mapping, artists checked by hand.
 */
function reviewBatch(string $csv, Realm $realm, User $user): ImportBatch
{
    $path = tempnam(sys_get_temp_dir(), 'review');
    file_put_contents($path, $csv);
    $batch = app(ImportBatches::class)->upload($user, $realm, new UploadedFile($path, 'export.csv', null, null, true), NoteVisibility::Shared);

    app(ImportProposer::class)->propose($batch, ImportMapping::fromArray([
        'columns' => ['Artist' => 'Artist.name', 'Title' => 'Work.title', 'release_id' => 'Work.external_ids.discogs'],
        'edges' => [['type' => 'MADE', 'from' => 'Artist', 'to' => 'Work']],
        'check_labels' => ['Artist'],
    ]));
    $batch->update(['status' => ImportBatchStatus::Review]);

    return $batch->fresh();
}

/**
 * Put two artists named Nova into the realm's graph, so a Nova row is a conflict.
 */
function reviewTwoNovas(Realm $realm): void
{
    test()->graph()->run(
        "CREATE (:Artist {id: 'nova-1', realm_id: \$realmId, name: 'Nova'}), (:Artist {id: 'nova-2', realm_id: \$realmId, name: 'Nova'})",
        ['realmId' => $realm->id],
    );
    test()->mentionBareNodes();
}

/**
 * The decisions stored on the batch's rows in row order.
 *
 * @return list<array<string, mixed>|null>
 */
function reviewDecisions(ImportBatch $batch): array
{
    return $batch->rows()->orderBy('row_number')->pluck('decision')->all();
}

it('records pick one for a conflict on every row that proposes it', function () {
    reviewTwoNovas($this->realm);
    $batch = reviewBatch("Artist,Title,release_id\nNova,Night Signals,100007\nNova,Daybreak Tapes,100023\nDelta Moth,Album 4,100004\n", $this->realm, $this->admin);

    app(ImportReview::class)->decide($this->admin, $batch, 'Artist|name:nova', ImportDecision::pick('nova-2'));

    expect(reviewDecisions($batch))->toBe([
        ['Artist|name:nova' => ['action' => 'pick', 'candidate' => 'nova-2']],
        ['Artist|name:nova' => ['action' => 'pick', 'candidate' => 'nova-2']],
        null,
    ]);
});

it('records keep both for a conflict and replaces an earlier decision', function () {
    reviewTwoNovas($this->realm);
    $batch = reviewBatch("Artist,Title,release_id\nNova,Night Signals,100007\n", $this->realm, $this->admin);
    $review = app(ImportReview::class);

    $review->decide($this->admin, $batch, 'Artist|name:nova', ImportDecision::pick('nova-1'));
    $review->decide($this->admin, $batch, 'Artist|name:nova', ImportDecision::keepBoth());

    expect(reviewDecisions($batch))->toBe([['Artist|name:nova' => ['action' => 'keep_both']]]);
});

it('records accept and reject for new entities of a check-by-hand label next to each other', function () {
    $batch = reviewBatch("Artist,Title,release_id\nNova,Night Signals,100007\nNova,Lunar Static,100031\nDelta Moth,Album 4,100004\n", $this->realm, $this->admin);
    $review = app(ImportReview::class);

    $review->decide($this->admin, $batch, 'Artist|name:nova', ImportDecision::reject());
    $review->decide($this->admin, $batch, 'Artist|name:delta moth', ImportDecision::accept());

    expect(reviewDecisions($batch))->toBe([
        ['Artist|name:nova' => ['action' => 'reject']],
        ['Artist|name:nova' => ['action' => 'reject']],
        ['Artist|name:delta moth' => ['action' => 'accept']],
    ]);
});

it('refuses a decision that does not fit the item', function (string $item, Closure $decision) {
    reviewTwoNovas($this->realm);
    $batch = reviewBatch("Artist,Title,release_id\nNova,Night Signals,100007\nDelta Moth,Album 4,100004\n", $this->realm, $this->admin);

    expect(fn () => app(ImportReview::class)->decide($this->admin, $batch, $item, $decision()))
        ->toThrow(ImportReviewRefused::class);

    expect(reviewDecisions($batch))->toBe([null, null]);
})->with([
    'accept on a conflict' => ['Artist|name:nova', fn () => ImportDecision::accept()],
    'pick a node that is not a candidate' => ['Artist|name:nova', fn () => ImportDecision::pick('someone-else')],
    'pick on a new entity' => ['Artist|name:delta moth', fn () => ImportDecision::pick('nova-1')],
    'keep both on a new entity' => ['Artist|name:delta moth', fn () => ImportDecision::keepBoth()],
    'reject a new entity of a label not checked by hand' => ['Work|discogs:100004', fn () => ImportDecision::reject()],
    'an item the batch does not propose' => ['Artist|name:nobody', fn () => ImportDecision::accept()],
]);

it('refuses decisions on a batch that is not in review', function (ImportBatchStatus $status) {
    $batch = reviewBatch("Artist,Title,release_id\nNova,Night Signals,100007\n", $this->realm, $this->admin);
    $batch->update(['status' => $status]);

    expect(fn () => app(ImportReview::class)->decide($this->admin, $batch, 'Artist|name:nova', ImportDecision::accept()))
        ->toThrow(ImportReviewRefused::class);
})->with([ImportBatchStatus::Uploaded, ImportBatchStatus::Proposing, ImportBatchStatus::Writing, ImportBatchStatus::Done, ImportBatchStatus::Undone]);

it('lets only realm admins and global admins decide', function (string $who, bool $allowed) {
    $batch = reviewBatch("Artist,Title,release_id\nNova,Night Signals,100007\n", $this->realm, $this->admin);
    $user = User::factory()->create(['is_global_admin' => $who === 'global admin']);

    if (in_array($who, ['contributor', 'reader'], true)) {
        app(MembershipManager::class)->add($user, $this->realm, $who === 'contributor' ? RealmRole::Contributor : RealmRole::ReaderAll);
    }

    $decide = fn () => app(ImportReview::class)->decide($user, $batch, 'Artist|name:nova', ImportDecision::accept());

    if ($allowed) {
        $decide();
        expect(reviewDecisions($batch))->toBe([['Artist|name:nova' => ['action' => 'accept']]]);
    } else {
        expect($decide)->toThrow(AuthorizationException::class);
        expect(reviewDecisions($batch))->toBe([null]);
    }
})->with([
    'global admin' => ['global admin', true],
    'contributor' => ['contributor', false],
    'reader' => ['reader', false],
    'outsider' => ['outsider', false],
]);

it('refuses to approve while a conflict is undecided', function () {
    Queue::fake();
    reviewTwoNovas($this->realm);
    $batch = reviewBatch("Artist,Title,release_id\nNova,Night Signals,100007\n", $this->realm, $this->admin);

    expect(fn () => app(ImportReview::class)->approve($this->admin, $batch))->toThrow(ImportReviewRefused::class, 'Artist|name:nova');

    expect($batch->fresh()->status)->toBe(ImportBatchStatus::Review);
    Queue::assertNothingPushed();
});

it('approves once every conflict is decided, leaving checked new entities accepted by default, and queues the write', function () {
    Queue::fake();
    reviewTwoNovas($this->realm);
    $batch = reviewBatch("Artist,Title,release_id\nNova,Night Signals,100007\nDelta Moth,Album 4,100004\n", $this->realm, $this->admin);
    app(ImportReview::class)->decide($this->admin, $batch, 'Artist|name:nova', ImportDecision::keepBoth());

    app(ImportReview::class)->approve($this->admin, $batch);

    expect($batch->fresh()->status)->toBe(ImportBatchStatus::Writing);
    Queue::assertPushed(WriteImportBatch::class, fn (WriteImportBatch $job) => $job->batchId === $batch->id);
});

it('approves a batch whose write failed again', function () {
    Queue::fake();
    $batch = reviewBatch("Artist,Title,release_id\nNova,Night Signals,100007\n", $this->realm, $this->admin);
    $batch->update(['status' => ImportBatchStatus::Failed, 'error' => 'Neo4j went away']);

    app(ImportReview::class)->approve($this->admin, $batch);

    expect($batch->fresh()->status)->toBe(ImportBatchStatus::Writing);
    Queue::assertPushed(WriteImportBatch::class);
});

it('refuses to approve a batch that is not in review', function (ImportBatchStatus $status, bool $proposed) {
    Queue::fake();
    $batch = reviewBatch("Artist,Title,release_id\nNova,Night Signals,100007\n", $this->realm, $this->admin);
    $batch->update(['status' => $status, 'counts' => $proposed ? $batch->counts : null]);

    expect(fn () => app(ImportReview::class)->approve($this->admin, $batch))->toThrow(ImportReviewRefused::class);

    expect($batch->fresh()->status)->toBe($status);
    Queue::assertNothingPushed();
})->with([
    'uploaded' => [ImportBatchStatus::Uploaded, false],
    'proposing' => [ImportBatchStatus::Proposing, false],
    'failed while proposing' => [ImportBatchStatus::Failed, false],
    'writing' => [ImportBatchStatus::Writing, true],
    'done' => [ImportBatchStatus::Done, true],
    'undone' => [ImportBatchStatus::Undone, true],
]);

it('lets only realm admins and global admins approve', function () {
    Queue::fake();
    $batch = reviewBatch("Artist,Title,release_id\nNova,Night Signals,100007\n", $this->realm, $this->admin);
    $contributor = User::factory()->create();
    app(MembershipManager::class)->add($contributor, $this->realm, RealmRole::Contributor);

    expect(fn () => app(ImportReview::class)->approve($contributor, $batch))->toThrow(AuthorizationException::class);

    expect($batch->fresh()->status)->toBe(ImportBatchStatus::Review);
    Queue::assertNothingPushed();
});

it('clears the decisions when a batch is proposed again, so a pick of a candidate that left the graph cannot be approved', function () {
    Queue::fake();
    reviewTwoNovas($this->realm);
    test()->graph()->run("CREATE (:Artist {id: 'nova-3', realm_id: \$realmId, name: 'Nova'})", ['realmId' => $this->realm->id]);
    test()->mentionBareNodes();
    $batch = reviewBatch("Artist,Title,release_id\nNova,Night Signals,100007\n", $this->realm, $this->admin);
    app(ImportReview::class)->decide($this->admin, $batch, 'Artist|name:nova', ImportDecision::pick('nova-3'));

    test()->graph()->run("MATCH (n:Artist {id: 'nova-3'}) DETACH DELETE n");
    app(ImportProposer::class)->propose($batch, ImportMapping::fromArray([
        'columns' => ['Artist' => 'Artist.name', 'Title' => 'Work.title', 'release_id' => 'Work.external_ids.discogs'],
        'edges' => [['type' => 'MADE', 'from' => 'Artist', 'to' => 'Work']],
        'check_labels' => ['Artist'],
    ]));

    expect(reviewDecisions($batch))->toBe([null])
        ->and(fn () => app(ImportReview::class)->approve($this->admin, $batch->fresh()))->toThrow(ImportReviewRefused::class, 'Artist|name:nova');
    Queue::assertNothingPushed();
});

it('refuses to write a row whose picked candidate is no longer proposed', function () {
    reviewTwoNovas($this->realm);
    $batch = reviewBatch("Artist,Title,release_id\nNova,Night Signals,100007\n", $this->realm, $this->admin);
    $row = $batch->rows()->sole();
    $row->update(['decision' => ['Artist|name:nova' => ImportDecision::pick('nova-3')->toArray()]]);

    expect(fn () => app(ImportRowWrites::class)->forRow($batch, $row->fresh()))
        ->toThrow(ImportReviewRefused::class, 'no longer proposed');
});
