<?php

use App\Extraction\ExtractionStatus;
use App\Extraction\Extractor;
use App\Extraction\OntologyTypeProposalStatus;
use App\Graph\GraphSchema;
use App\Models\Extraction;
use App\Models\Note;
use App\Models\OntologyTypeProposal;
use App\Models\Realm;
use App\Models\User;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    app(GraphSchema::class)->apply();
    $this->realm = Realm::factory()->create();
    $this->author = User::factory()->create();
    app(MembershipManager::class)->add($this->author, $this->realm, RealmRole::Contributor);
});

/**
 * Extract a fresh note whose reply proposes the relationship type COLLECTS under the given spelling.
 */
function extractCollects(string $spelling = 'COLLECTS'): Extraction
{
    $note = Note::factory()->create(['realm_id' => test()->realm->id, 'author_id' => test()->author->id, 'text' => 'I collect stamps']);
    test()->fakeModels()->replyWith(json_encode([
        'nodes' => [
            ['key' => 'me', 'id' => null, 'label' => 'Person', 'properties' => ['name' => 'Bas']],
            ['key' => 'stamps', 'id' => null, 'label' => 'Collection', 'properties' => ['name' => 'Stamps']],
        ],
        'edges' => [['from' => 'me', 'type' => $spelling, 'to' => 'stamps', 'valid_from' => null, 'confidence' => 0.7]],
        'new_types' => [['kind' => 'relationship', 'name' => $spelling, 'description' => 'A person collects things']],
    ]));

    return app(Extractor::class)->extract($note);
}

it('keeps one open proposal when two extractions propose the same type, in any spelling', function () {
    $first = extractCollects();
    $second = extractCollects('collects');

    $proposal = OntologyTypeProposal::sole();
    expect($proposal->name)->toBe('COLLECTS')
        ->and($proposal->extraction_id)->toBe($first->id)
        ->and($second->status)->toBe(ExtractionStatus::Proposed)
        ->and($second->items()->where('key', 'me-COLLECTS->stamps')->exists())->toBeTrue();
});

it('allows a new proposal once the old one is approved or rejected', function (OntologyTypeProposalStatus $decided) {
    extractCollects();
    OntologyTypeProposal::query()->update(['status' => $decided]);

    extractCollects();

    expect(OntologyTypeProposal::query()->where('status', OntologyTypeProposalStatus::Proposed)->count())->toBe(1)
        ->and(OntologyTypeProposal::count())->toBe(2);
})->with([OntologyTypeProposalStatus::Approved, OntologyTypeProposalStatus::Rejected]);

it('refuses a second open proposal of the same kind and name in the database', function () {
    $row = ['realm_id' => $this->realm->id, 'kind' => 'label', 'name' => 'Vehicle', 'status' => OntologyTypeProposalStatus::Proposed];
    OntologyTypeProposal::create($row);

    expect(fn () => OntologyTypeProposal::create($row))->toThrow(UniqueConstraintViolationException::class);
});

it('allows the same name as a label and as a relationship type', function () {
    OntologyTypeProposal::create(['realm_id' => $this->realm->id, 'kind' => 'label', 'name' => 'Owner', 'status' => OntologyTypeProposalStatus::Proposed]);
    OntologyTypeProposal::create(['realm_id' => $this->realm->id, 'kind' => 'relationship', 'name' => 'Owner', 'status' => OntologyTypeProposalStatus::Proposed]);

    expect(OntologyTypeProposal::count())->toBe(2);
});
