<?php

use App\Extraction\ExtractionItemStatus;
use App\Extraction\ExtractionReview;
use App\Extraction\ExtractionStatus;
use App\Extraction\Extractor;
use App\Extraction\OntologyGovernance;
use App\Extraction\OntologyTypeProposalStatus;
use App\Graph\GraphSchema;
use App\Graph\Ontology;
use App\Graph\OntologyAdditionRefused;
use App\Graph\OntologyAdditions;
use App\Models\Extraction;
use App\Models\Note;
use App\Models\OntologyTypeProposal;
use App\Models\Realm;
use App\Models\User;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    app(GraphSchema::class)->apply();
    $this->additionsPath = tempnam(sys_get_temp_dir(), 'additions');
    file_put_contents($this->additionsPath, json_encode(['labels' => new stdClass(), 'relationships' => new stdClass()]));
    app()->instance(OntologyAdditions::class, new OntologyAdditions($this->additionsPath));

    $this->realm = Realm::factory()->create();
    $this->author = User::factory()->create();
    $this->admin = User::factory()->globalAdmin()->create();
    app(MembershipManager::class)->add($this->author, $this->realm, RealmRole::Contributor);
});

afterEach(function () {
    @unlink($this->additionsPath);
});

/**
 * Extract a note whose reply proposes a new relationship type COLLECTS and a new label Pet.
 *
 * @param Realm|null $realm The realm of the note, the test realm by default.
 */
function extractWithNewTypes(?Realm $realm = null, string $text = 'I collect stamps and own a cat'): Extraction
{
    if ($realm !== null) {
        app(MembershipManager::class)->add(test()->author, $realm, RealmRole::Contributor);
    }

    $realm ??= test()->realm;
    $note = Note::factory()->create(['realm_id' => $realm->id, 'author_id' => test()->author->id, 'text' => $text]);
    test()->fakeModels()->replyWith(json_encode([
        'nodes' => [
            ['key' => 'me', 'id' => null, 'label' => 'Person', 'properties' => ['name' => 'Bas']],
            ['key' => 'stamps', 'id' => null, 'label' => 'Collection', 'properties' => ['name' => 'Stamps']],
            ['key' => 'cat', 'id' => null, 'label' => 'Pet', 'properties' => ['name' => 'Tom']],
        ],
        'edges' => [
            ['from' => 'me', 'type' => 'COLLECTS', 'to' => 'stamps', 'valid_from' => null, 'confidence' => 0.7],
            ['from' => 'me', 'type' => 'LIKES', 'to' => 'cat', 'valid_from' => null, 'confidence' => 0.8],
        ],
        'new_types' => [
            ['kind' => 'relationship', 'name' => 'COLLECTS', 'description' => 'A person collects things'],
            ['kind' => 'label', 'name' => 'Pet', 'description' => 'A pet animal'],
        ],
    ]));

    return app(Extractor::class)->extract($note);
}

/**
 * Return the statuses of an extraction's items keyed by item key.
 *
 * @return array<string, ExtractionItemStatus>
 */
function itemStatuses(Extraction $extraction): array
{
    return $extraction->items()->get()->mapWithKeys(fn ($item) => [$item->key => $item->status])->all();
}

it('approving a relationship type adds it and makes its waiting edges reviewable', function () {
    $extraction = extractWithNewTypes();
    $proposal = OntologyTypeProposal::where('name', 'COLLECTS')->sole();

    app(OntologyGovernance::class)->approve($proposal, $this->admin, 'A person collects things', ['Person'], ['Collection']);

    expect(itemStatuses($extraction)['me-COLLECTS->stamps'])->toBe(ExtractionItemStatus::Proposed)
        ->and((new Ontology())->assertRelationship('COLLECTS', 'Person', 'Collection'))->toBe('COLLECTS')
        ->and(json_decode(file_get_contents($this->additionsPath), true)['relationships']['COLLECTS']['description'])->toBe('A person collects things')
        ->and($proposal->fresh()->status)->toBe(OntologyTypeProposalStatus::Approved)
        ->and($proposal->fresh()->decided_by)->toBe($this->admin->id)
        ->and($proposal->fresh()->decided_at)->not->toBeNull();
});

it('approving a label makes its nodes reviewable, drops edges the ontology does not allow to it, and applies the graph schema', function () {
    $extraction = extractWithNewTypes();
    $before = itemStatuses($extraction);
    expect($before['cat'])->toBe(ExtractionItemStatus::WaitingType)
        ->and($before['me-LIKES->cat'])->toBe(ExtractionItemStatus::WaitingType);

    app(OntologyGovernance::class)->approve(OntologyTypeProposal::where('name', 'Pet')->sole(), $this->admin, 'A pet animal');

    $after = itemStatuses($extraction);
    expect($after['cat'])->toBe(ExtractionItemStatus::Proposed)
        ->and($after['me-LIKES->cat'])->toBe(ExtractionItemStatus::Dropped)
        ->and($after['me-COLLECTS->stamps'])->toBe(ExtractionItemStatus::WaitingType);

    $constraints = collect($this->graph()->run('SHOW CONSTRAINTS YIELD name RETURN name')->toArray())->map(fn ($row) => $row['name']);
    expect($constraints)->toContain('Pet_id_unique');
});

it('drops a waiting edge whose endpoints the approved type does not allow', function () {
    $extraction = extractWithNewTypes();
    $extraction->items()->where('key', 'me-COLLECTS->stamps')->update(['proposal' => ['from' => 'me', 'type' => 'COLLECTS', 'to' => 'me', 'valid_from' => null]]);

    app(OntologyGovernance::class)->approve(OntologyTypeProposal::where('name', 'COLLECTS')->sole(), $this->admin, 'x', ['Person'], ['Collection']);

    expect(itemStatuses($extraction)['me-COLLECTS->stamps'])->toBe(ExtractionItemStatus::Dropped);
});

it('makes an edge to a new label reviewable once both its label and its type are approved', function () {
    $extraction = extractWithNewTypes();
    $extraction->items()->where('key', 'me-COLLECTS->stamps')->update(['proposal' => ['from' => 'me', 'type' => 'COLLECTS', 'to' => 'cat', 'valid_from' => null]]);
    $governance = app(OntologyGovernance::class);

    $governance->approve(OntologyTypeProposal::where('name', 'Pet')->sole(), $this->admin, 'A pet animal');
    $governance->approve(OntologyTypeProposal::where('name', 'COLLECTS')->sole(), $this->admin, 'x', ['Person'], ['Pet']);

    expect(itemStatuses($extraction)['me-COLLECTS->stamps'])->toBe(ExtractionItemStatus::Proposed);
});

it('moves the waiting items of every realm that used the type', function () {
    $other = Realm::factory()->create();
    $first = extractWithNewTypes();
    $second = extractWithNewTypes($other, 'I collect coins');

    app(OntologyGovernance::class)->approve(OntologyTypeProposal::where('name', 'COLLECTS')->sole(), $this->admin, 'x', ['Person'], ['Collection']);

    expect(itemStatuses($first)['me-COLLECTS->stamps'])->toBe(ExtractionItemStatus::Proposed)
        ->and(itemStatuses($second)['me-COLLECTS->stamps'])->toBe(ExtractionItemStatus::Proposed);
});

it('leaves superseded extractions alone', function () {
    $extraction = extractWithNewTypes();
    $extraction->update(['status' => ExtractionStatus::Superseded]);

    app(OntologyGovernance::class)->approve(OntologyTypeProposal::where('name', 'COLLECTS')->sole(), $this->admin, 'x', ['Person'], ['Collection']);

    expect(itemStatuses($extraction)['me-COLLECTS->stamps'])->toBe(ExtractionItemStatus::WaitingType);
});

it('rejecting a type drops the items that use it and the edges touching them', function () {
    $extraction = extractWithNewTypes();
    $proposal = OntologyTypeProposal::where('name', 'Pet')->sole();

    app(OntologyGovernance::class)->reject($proposal, $this->admin);

    $statuses = itemStatuses($extraction);
    expect($statuses['cat'])->toBe(ExtractionItemStatus::Dropped)
        ->and($statuses['me-LIKES->cat'])->toBe(ExtractionItemStatus::Dropped)
        ->and($statuses['me'])->toBe(ExtractionItemStatus::Proposed)
        ->and($statuses['me-COLLECTS->stamps'])->toBe(ExtractionItemStatus::WaitingType)
        ->and($proposal->fresh()->status)->toBe(OntologyTypeProposalStatus::Rejected)
        ->and($proposal->fresh()->decided_by)->toBe($this->admin->id)
        ->and(json_decode(file_get_contents($this->additionsPath), true)['labels'])->toBe([]);
});

it('rejecting a relationship type drops its edges', function () {
    $extraction = extractWithNewTypes();

    app(OntologyGovernance::class)->reject(OntologyTypeProposal::where('name', 'COLLECTS')->sole(), $this->admin);

    expect(itemStatuses($extraction)['me-COLLECTS->stamps'])->toBe(ExtractionItemStatus::Dropped);
});

it('refuses to decide a proposal twice', function () {
    extractWithNewTypes();
    $proposal = OntologyTypeProposal::where('name', 'Pet')->sole();
    app(OntologyGovernance::class)->reject($proposal, $this->admin);

    expect(fn () => app(OntologyGovernance::class)->approve($proposal->fresh(), $this->admin, 'x'))->toThrow(OntologyAdditionRefused::class)
        ->and(fn () => app(OntologyGovernance::class)->reject($proposal->fresh(), $this->admin))->toThrow(OntologyAdditionRefused::class);
});

it('leaves the proposal and its items untouched when the addition is refused', function () {
    $extraction = extractWithNewTypes();
    $proposal = OntologyTypeProposal::where('name', 'COLLECTS')->sole();

    expect(fn () => app(OntologyGovernance::class)->approve($proposal, $this->admin, 'x', [], []))->toThrow(OntologyAdditionRefused::class);

    expect($proposal->fresh()->status)->toBe(OntologyTypeProposalStatus::Proposed)
        ->and(itemStatuses($extraction)['me-COLLECTS->stamps'])->toBe(ExtractionItemStatus::WaitingType);
});

it('drops a waiting edge whose endpoint a reviewer edited to a label the approved type does not allow', function () {
    $extraction = extractWithNewTypes();
    app(ExtractionReview::class)->edit($this->author, $extraction->items()->where('key', 'stamps')->sole(), ['label' => 'Artist']);

    app(OntologyGovernance::class)->approve(OntologyTypeProposal::where('name', 'COLLECTS')->sole(), $this->admin, 'x', ['Person'], ['Collection']);

    expect(itemStatuses($extraction)['me-COLLECTS->stamps'])->toBe(ExtractionItemStatus::Dropped);
});

it('writes no addition when recording the approval fails, so the file never holds a type whose proposal is still open', function () {
    extractWithNewTypes();
    $proposal = OntologyTypeProposal::where('name', 'COLLECTS')->sole();
    OntologyTypeProposal::updating(fn () => throw new RuntimeException('database gone'));

    expect(fn () => app(OntologyGovernance::class)->approve($proposal, $this->admin, 'x', ['Person'], ['Collection']))->toThrow(RuntimeException::class, 'database gone');

    expect(json_decode(file_get_contents($this->additionsPath), true)['relationships'])->toBe([])
        ->and($proposal->fresh()->status)->toBe(OntologyTypeProposalStatus::Proposed);
});

it('marks the extraction reviewed when rejecting a type drops its last open item', function () {
    $note = Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $this->author->id, 'text' => 'I own a cat']);
    test()->fakeModels()->replyWith(json_encode([
        'nodes' => [['key' => 'cat', 'id' => null, 'label' => 'Pet', 'properties' => ['name' => 'Tom']]],
        'edges' => [],
        'new_types' => [['kind' => 'label', 'name' => 'Pet', 'description' => 'A pet animal']],
    ]));
    $extraction = app(Extractor::class)->extract($note);

    app(OntologyGovernance::class)->reject(OntologyTypeProposal::where('name', 'Pet')->sole(), $this->admin);

    expect($extraction->fresh()->status)->toBe(ExtractionStatus::Reviewed);
});

it('keeps the extraction proposed when a rejection leaves other items open', function () {
    $extraction = extractWithNewTypes();

    app(OntologyGovernance::class)->reject(OntologyTypeProposal::where('name', 'Pet')->sole(), $this->admin);

    expect($extraction->fresh()->status)->toBe(ExtractionStatus::Proposed);
});

it('marks the extraction reviewed when an approval drops its last open edge', function () {
    $note = Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $this->author->id, 'text' => 'I collect Björk']);
    test()->fakeModels()->replyWith(json_encode([
        'nodes' => [
            ['key' => 'me', 'id' => null, 'label' => 'Person', 'properties' => ['name' => 'Bas']],
            ['key' => 'bjork', 'id' => null, 'label' => 'Artist', 'properties' => ['name' => 'Björk']],
        ],
        'edges' => [['from' => 'me', 'type' => 'COLLECTS', 'to' => 'bjork', 'valid_from' => null, 'confidence' => 0.7]],
        'new_types' => [['kind' => 'relationship', 'name' => 'COLLECTS', 'description' => 'A person collects things']],
    ]));
    $extraction = app(Extractor::class)->extract($note);
    app(ExtractionReview::class)->approveAll($this->author, $extraction);
    expect($extraction->fresh()->status)->toBe(ExtractionStatus::Proposed);

    app(OntologyGovernance::class)->approve(OntologyTypeProposal::where('name', 'COLLECTS')->sole(), $this->admin, 'x', ['Person'], ['Collection']);

    expect(itemStatuses($extraction)['me-COLLECTS->bjork'])->toBe(ExtractionItemStatus::Dropped)
        ->and($extraction->fresh()->status)->toBe(ExtractionStatus::Reviewed);
});

it('restarts the queue workers after an approval and not after a rejection', function () {
    extractWithNewTypes();
    $before = Cache::get('illuminate:queue:restart');

    app(OntologyGovernance::class)->reject(OntologyTypeProposal::where('name', 'Pet')->sole(), $this->admin);
    expect(Cache::get('illuminate:queue:restart'))->toBe($before);

    $this->travel(5)->seconds();
    app(OntologyGovernance::class)->approve(OntologyTypeProposal::where('name', 'COLLECTS')->sole(), $this->admin, 'x', ['Person'], ['Collection']);

    expect(Cache::get('illuminate:queue:restart'))->not->toBe($before);
});

it('refuses a user who is not a global admin', function () {
    extractWithNewTypes();
    $proposal = OntologyTypeProposal::where('name', 'Pet')->sole();

    expect(fn () => app(OntologyGovernance::class)->approve($proposal, $this->author, 'x'))->toThrow(Illuminate\Auth\Access\AuthorizationException::class)
        ->and(fn () => app(OntologyGovernance::class)->reject($proposal, $this->author))->toThrow(Illuminate\Auth\Access\AuthorizationException::class);
});
