<?php

use App\Imports\ImportBatches;
use App\Imports\ImportBatchStatus;
use App\Imports\ImportDecision;
use App\Imports\ImportMapping;
use App\Imports\ImportProposer;
use App\Imports\ImportReview;
use App\Imports\ImportReviewRefused;
use App\Models\ImportBatch;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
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
