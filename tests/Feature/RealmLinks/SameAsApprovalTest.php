<?php

use App\Graph\EdgeWrite;
use App\Graph\GraphAmendmentKind;
use App\Graph\GraphWrite;
use App\Graph\GraphWriter;
use App\Graph\GraphWriteRefused;
use App\Graph\ManualEntry;
use App\Graph\NodeWrite;
use App\Graph\Provenance;
use App\Graph\SameAsLink;
use App\Models\GraphAmendment;
use App\Models\Realm;
use App\Models\RealmLink;
use App\Models\SameAsProposal;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\RealmLinks\RealmLinker;
use App\RealmLinks\RealmLinkRefused;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

/**
 * The id of the node of the realm with the name.
 */
function sameAsNode(Realm $realm, string $name): string
{
    return test()->graph()->run('MATCH (n {realm_id: $r, name: $name}) RETURN n.id AS id', ['r' => $realm->id, 'name' => $name])->first()->get('id');
}

/**
 * Every SAME_AS edge as a map of its endpoints and properties.
 *
 * @return list<array<string, mixed>>
 */
function sameAsEdges(): array
{
    return collect(test()->graph()->run(
        'MATCH (a)-[r:SAME_AS]->(b) RETURN a.id AS from, b.id AS to, r.id AS id, r.realm_id AS realm_id, r.linked_realm_id AS linked_realm_id, r.realm_link_id AS realm_link_id, r.author_id AS author_id, toString(r.valid_to) AS valid_to, r.valid_from IS NOT NULL AS has_valid_from',
    ))->map(fn ($row) => $row->toArray())->all();
}

beforeEach(function () {
    $this->admin = User::factory()->create(['is_global_admin' => true]);
    $this->a = Realm::factory()->create();
    $this->b = Realm::factory()->create();
    app(ManualEntry::class)->addFact($this->admin, $this->a, ['label' => 'Person', 'name' => 'Bas'], 'LIVES_IN', ['label' => 'Place', 'name' => 'Utrecht']);
    app(ManualEntry::class)->addFact($this->admin, $this->b, ['label' => 'Person', 'name' => 'Bas'], 'LIKES', ['label' => 'Genre', 'name' => 'Trip-hop']);
    $this->basA = sameAsNode($this->a, 'Bas');
    $this->basB = sameAsNode($this->b, 'Bas');
    $this->link = app(RealmLinker::class)->link($this->admin, $this->a, $this->b);
    $this->proposal = $this->link->proposals()->where('node_a_id', $this->basA)->firstOrFail();
});

it('records a same_as amendment and writes the SAME_AS edge across the realms on approval', function () {
    app(RealmLinker::class)->approve($this->admin, $this->proposal);

    $amendment = GraphAmendment::query()->sole();
    $edges = sameAsEdges();

    expect($this->proposal->refresh()->status)->toBe(SameAsProposal::APPROVED)
        ->and($this->proposal->decided_by)->toBe($this->admin->id)
        ->and($this->proposal->decided_at)->not->toBeNull()
        ->and($amendment->kind)->toBe(GraphAmendmentKind::SameAs)
        ->and($amendment->realm_id)->toBe($this->a->id)
        ->and($amendment->node_ids)->toBe([$this->basA, $this->basB])
        ->and($amendment->payload['realm_link_id'])->toBe($this->link->id)
        ->and($amendment->payload['linked_realm_id'])->toBe($this->b->id)
        ->and($edges)->toHaveCount(1)
        ->and($edges[0])->toMatchArray([
            'from' => $this->basA,
            'to' => $this->basB,
            'id' => EdgeWrite::idOf($this->a->id, 'link', (string) $this->link->id, 'SAME_AS', $this->basA, $this->basB),
            'realm_id' => $this->a->id,
            'linked_realm_id' => $this->b->id,
            'realm_link_id' => $this->link->id,
            'author_id' => $this->admin->id,
            'valid_to' => null,
            'has_valid_from' => true,
        ]);
});

it('writes nothing on rejection', function () {
    app(RealmLinker::class)->reject($this->admin, $this->proposal);

    expect($this->proposal->refresh()->status)->toBe(SameAsProposal::REJECTED)
        ->and($this->proposal->decided_by)->toBe($this->admin->id)
        ->and(GraphAmendment::count())->toBe(0)
        ->and(sameAsEdges())->toBe([]);
});

it('refuses deciding a proposal twice', function (string $first, string $second) {
    app(RealmLinker::class)->{$first}($this->admin, $this->proposal);

    expect(fn () => app(RealmLinker::class)->{$second}($this->admin, $this->proposal->refresh()))->toThrow(RealmLinkRefused::class)
        ->and(GraphAmendment::count())->toBe($first === 'approve' ? 1 : 0);
})->with([['approve', 'approve'], ['approve', 'reject'], ['reject', 'approve']]);

it('refuses deciding for anyone but a global admin', function (string $decision) {
    $realmAdmin = User::factory()->create();
    app(MembershipManager::class)->add($realmAdmin, $this->a, RealmRole::RealmAdmin);
    app(MembershipManager::class)->add($realmAdmin, $this->b, RealmRole::RealmAdmin);

    expect(fn () => app(RealmLinker::class)->{$decision}($realmAdmin->refresh(), $this->proposal))->toThrow(AuthorizationException::class)
        ->and($this->proposal->refresh()->status)->toBe(SameAsProposal::OPEN)
        ->and(sameAsEdges())->toBe([]);
})->with(['approve', 'reject']);

it('refuses a SAME_AS through a link that is not active', function () {
    RealmLink::query()->whereKey($this->link->id)->update(['unlinked_at' => now(), 'unlinked_by' => $this->admin->id]);

    app(GraphWriter::class)->write(new SameAsLink($this->a->id, $this->b->id, $this->link->id, $this->basA, $this->basB, $this->admin->id, now(), 1));
})->throws(GraphWriteRefused::class, 'not an active link');

it('refuses a SAME_AS whose ends are not in the link\'s realms in order or differ in label', function (string $case) {
    $utrecht = sameAsNode($this->a, 'Utrecht');
    [$from, $to] = match ($case) {
        'swapped' => [$this->basB, $this->basA],
        'same realm' => [$this->basA, $utrecht],
        'other label' => [$utrecht, $this->basB],
    };

    app(GraphWriter::class)->write(new SameAsLink($this->a->id, $this->b->id, $this->link->id, $from, $to, $this->admin->id, now(), 1));
})->with(['swapped', 'same realm', 'other label'])->throws(GraphWriteRefused::class);

it('refuses a SAME_AS edge in a plain graph write', function () {
    $write = new GraphWrite(
        realmId: $this->a->id,
        provenance: new Provenance(authorId: $this->admin->id, visibility: NoteVisibility::Shared, importRowId: 1, importBatchId: 1),
        nodes: [new NodeWrite('Person', 'twin', ['name' => 'Twin'])],
        edges: [new EdgeWrite('SAME_AS', 'twin', $this->basA)],
    );

    app(GraphWriter::class)->write($write);
})->throws(GraphWriteRefused::class, 'SAME_AS');

it('still refuses any other edge to a node of another realm', function () {
    $write = new GraphWrite(
        realmId: $this->a->id,
        provenance: new Provenance(authorId: $this->admin->id, visibility: NoteVisibility::Shared, importRowId: 1, importBatchId: 1),
        edges: [new EdgeWrite('PARTNER_OF', $this->basA, $this->basB)],
    );

    app(GraphWriter::class)->write($write);
})->throws(GraphWriteRefused::class, 'another realm');
