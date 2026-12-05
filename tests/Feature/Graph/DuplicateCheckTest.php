<?php

use App\Graph\DuplicateCheck;
use App\Graph\GraphAmendments;
use App\Graph\ManualEntry;
use App\Graph\NodeMerge;
use App\Models\MergeCandidate;
use App\Models\Realm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    $this->admin = User::factory()->globalAdmin()->create();
    $this->realm = Realm::factory()->create();
    $this->entry = app(ManualEntry::class);
});

/**
 * Add a person to the realm and return the node id.
 *
 * @param list<string> $aliases
 */
function addNode(string $name, array $aliases = []): string
{
    return test()->entry->addPerson(test()->admin, test()->realm, $name, $aliases)->payload['nodes'][0]['id'];
}

it('pairs nodes of one label with equal normalised names once', function () {
    $jan = addNode('Jan');
    $janSpace = addNode('jan ');
    addNode('Eva');

    expect(app(DuplicateCheck::class)->run($this->realm))->toBe(1);
    expect(app(DuplicateCheck::class)->run($this->realm))->toBe(0);

    $candidate = MergeCandidate::query()->sole();
    expect([$candidate->node_a_id, $candidate->node_b_id])->toBe(collect([$jan, $janSpace])->sort()->values()->all())
        ->and($candidate->label)->toBe('Person')
        ->and($candidate->status)->toBe(MergeCandidate::OPEN)
        ->and($candidate->realm_id)->toBe($this->realm->id);
});

it('pairs nodes with an overlapping alias or an alias equal to a name', function () {
    addNode('Jan', ['Johnny']);
    addNode('John', ['johnny']);
    addNode('Eva');
    addNode('Evelyn', ['Eva']);

    app(DuplicateCheck::class)->run($this->realm);

    expect(MergeCandidate::count())->toBe(2);
});

it('never pairs nodes of different labels or of different realms', function () {
    addNode('Oasis');
    $this->entry->addFact($this->admin, $this->realm, addNode('Hub'), 'LIKES', ['label' => 'Artist', 'name' => 'Oasis']);
    $other = Realm::factory()->create();
    $this->entry->addPerson($this->admin, $other, 'Oasis');

    app(DuplicateCheck::class)->run($this->realm);

    expect(MergeCandidate::count())->toBe(0);
});

it('skips dismissed and merged pairs', function () {
    addNode('Jan');
    addNode('Jan ');
    app(DuplicateCheck::class)->run($this->realm);
    MergeCandidate::query()->sole()->update(['status' => MergeCandidate::DISMISSED]);

    expect(app(DuplicateCheck::class)->run($this->realm))->toBe(0)
        ->and(MergeCandidate::query()->sole()->status)->toBe(MergeCandidate::DISMISSED);
});

it('drops open pairs that no longer match, for example after a merge', function () {
    $jan = addNode('Jan');
    $other = addNode('Jan ');
    app(DuplicateCheck::class)->run($this->realm);

    app(NodeMerge::class)->merge($this->admin, $this->realm, $jan, $other);
    app(DuplicateCheck::class)->run($this->realm);

    expect(MergeCandidate::count())->toBe(0);
});

it('lists relationship types with fewer valid edges than the threshold', function () {
    config(['ithildin.duplicates.rare_type_threshold' => 3]);
    $jan = addNode('Jan');
    $eva = addNode('Eva');
    $this->entry->addFact($this->admin, $this->realm, $jan, 'LIKES', ['label' => 'Genre', 'name' => 'Trip-hop']);
    $this->entry->addFact($this->admin, $this->realm, $jan, 'LIKES', ['label' => 'Genre', 'name' => 'Jazz']);
    $this->entry->addFact($this->admin, $this->realm, $jan, 'LIKES', ['label' => 'Genre', 'name' => 'Soul']);
    $this->entry->addFact($this->admin, $this->realm, $jan, 'PARTNER_OF', $eva);

    expect(app(DuplicateCheck::class)->rareTypes($this->realm))->toBe(['PARTNER_OF' => 1]);
});

it('does not count closed edges as valid', function () {
    config(['ithildin.duplicates.rare_type_threshold' => 3]);
    $jan = addNode('Jan');
    $eva = addNode('Eva');
    $this->entry->addFact($this->admin, $this->realm, $jan, 'PARTNER_OF', $eva);
    foreach (['Trip-hop', 'Jazz', 'Soul'] as $genre) {
        $this->entry->addFact($this->admin, $this->realm, $jan, 'LIKES', ['label' => 'Genre', 'name' => $genre]);
    }
    $this->graph()->run("MATCH ()-[r:LIKES {realm_id: \$r}]->(:Genre {name: 'Soul'}) SET r.valid_to = datetime('2000-01-01T00:00:00Z')", ['r' => $this->realm->id]);

    expect(app(DuplicateCheck::class)->rareTypes($this->realm))->toHaveKeys(['PARTNER_OF', 'LIKES']);
});
