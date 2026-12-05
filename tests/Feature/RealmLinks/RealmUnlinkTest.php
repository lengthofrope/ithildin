<?php

use App\Graph\GraphAmendmentKind;
use App\Graph\GraphRebuilder;
use App\Graph\ManualEntry;
use App\Graph\NodeMerge;
use App\Models\GraphAmendment;
use App\Models\Realm;
use App\Models\SameAsProposal;
use App\Models\User;
use App\RealmLinks\RealmLinker;
use App\RealmLinks\RealmLinkRefused;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

/**
 * Every SAME_AS edge as "from|to|id|realm_id|linked_realm_id|realm_link_id|valid_from|valid_to|closed_by_amendment", sorted.
 *
 * @return list<string>
 */
function linkEdges(): array
{
    return collect(test()->graph()->run(
        'MATCH (a)-[r:SAME_AS]->(b) RETURN a.id AS a, b.id AS b, r.id AS id, r.realm_id AS realm, r.linked_realm_id AS linked, r.realm_link_id AS link, toString(r.valid_from) AS vf, toString(r.valid_to) AS vt, r.closed_by_amendment AS c',
    ))->map(fn ($row) => implode('|', array_map(fn ($value) => (string) $value, $row->toArray())))->sort()->values()->all();
}

/**
 * The id of the node of the realm with the name.
 */
function unlinkNode(Realm $realm, string $name): string
{
    return test()->graph()->run('MATCH (n {realm_id: $r, name: $name}) RETURN n.id AS id', ['r' => $realm->id, 'name' => $name])->first()->get('id');
}

beforeEach(function () {
    $this->admin = User::factory()->create(['is_global_admin' => true]);
    $this->a = Realm::factory()->create();
    $this->b = Realm::factory()->create();
    $entry = app(ManualEntry::class);
    $entry->addFact($this->admin, $this->a, ['label' => 'Person', 'name' => 'Bas'], 'LIVES_IN', ['label' => 'Place', 'name' => 'Utrecht']);
    $entry->addFact($this->admin, $this->b, ['label' => 'Person', 'name' => 'Bas'], 'LIKES', ['label' => 'Genre', 'name' => 'Trip-hop']);
    $entry->addFact($this->admin, $this->a, ['label' => 'Person', 'name' => 'Eva'], 'LIVES_IN', ['label' => 'Place', 'name' => 'Utrecht']);
    $entry->addFact($this->admin, $this->b, ['label' => 'Person', 'name' => 'Eva'], 'LIKES', ['label' => 'Genre', 'name' => 'Trip-hop']);
    $this->link = app(RealmLinker::class)->link($this->admin, $this->a, $this->b);
    $this->bas = $this->link->proposals()->where('name_a', 'Bas')->firstOrFail();
    $this->eva = $this->link->proposals()->where('name_a', 'Eva')->firstOrFail();
    app(RealmLinker::class)->approve($this->admin, $this->bas);
});

it('closes every SAME_AS of the link with valid_to through an unlink amendment', function () {
    $this->travel(1)->minutes();
    app(RealmLinker::class)->unlink($this->admin, $this->link);

    $amendment = GraphAmendment::query()->where('kind', GraphAmendmentKind::Unlink)->sole();
    $edge = $this->graph()->run('MATCH ()-[r:SAME_AS]->() RETURN r.valid_to IS NOT NULL AS closed, r.closed_by_amendment AS c, r.realm_link_id AS link')->first();

    expect($this->link->refresh()->isActive())->toBeFalse()
        ->and($this->link->unlinked_by)->toBe($this->admin->id)
        ->and($amendment->realm_id)->toBe($this->a->id)
        ->and($amendment->payload['realm_link_id'])->toBe($this->link->id)
        ->and($edge->get('closed'))->toBeTrue()
        ->and($edge->get('c'))->toBe($amendment->id)
        ->and($edge->get('link'))->toBe($this->link->id);
});

it('refuses approving or rejecting an open proposal after the unlink', function (string $decision) {
    app(RealmLinker::class)->unlink($this->admin, $this->link);

    expect(fn () => app(RealmLinker::class)->{$decision}($this->admin, $this->eva))->toThrow(RealmLinkRefused::class)
        ->and($this->eva->refresh()->status)->toBe(SameAsProposal::OPEN)
        ->and(linkEdges())->toHaveCount(1);
})->with(['approve', 'reject']);

it('refuses unlinking twice and refuses anyone but a global admin', function () {
    $user = User::factory()->create();

    expect(fn () => app(RealmLinker::class)->unlink($user, $this->link))->toThrow(AuthorizationException::class);

    app(RealmLinker::class)->unlink($this->admin, $this->link);

    expect(fn () => app(RealmLinker::class)->unlink($this->admin, $this->link->refresh()))->toThrow(RealmLinkRefused::class)
        ->and(GraphAmendment::where('kind', GraphAmendmentKind::Unlink)->count())->toBe(1);
});

it('leaves SAME_AS edges of another link of one of the realms open', function () {
    $c = Realm::factory()->create();
    app(ManualEntry::class)->addFact($this->admin, $c, ['label' => 'Person', 'name' => 'Bas'], 'LIKES', ['label' => 'Genre', 'name' => 'Jazz']);
    $other = app(RealmLinker::class)->link($this->admin, $this->a, $c);
    app(RealmLinker::class)->approve($this->admin, $other->proposals()->firstOrFail());

    app(RealmLinker::class)->unlink($this->admin, $this->link);

    expect($this->graph()->run('MATCH ()-[r:SAME_AS {realm_link_id: $id}]->() RETURN r.valid_to IS NULL AS open', ['id' => $other->id])->first()->get('open'))->toBeTrue();
});

it('reproduces the links and closures in a rebuild of either realm', function (string $side) {
    app(RealmLinker::class)->approve($this->admin, $this->eva);
    $this->travel(1)->minutes();
    app(RealmLinker::class)->unlink($this->admin, $this->link);
    $relinked = app(RealmLinker::class)->link($this->admin, $this->a, $this->b);
    expect($relinked->proposals()->count())->toBe(0);
    $before = linkEdges();

    app(GraphRebuilder::class)->rebuild($side === 'a' ? $this->a : $this->b);

    expect(linkEdges())->toBe($before)->and($before)->toHaveCount(2);
})->with(['a', 'b']);

it('reproduces an open SAME_AS in a rebuild of either realm', function (string $side) {
    $before = linkEdges();

    app(GraphRebuilder::class)->rebuild($side === 'a' ? $this->a : $this->b);

    expect(linkEdges())->toBe($before)->and($before)->toHaveCount(1);
})->with(['a', 'b']);

it('keeps a SAME_AS on the survivor when its end in the other realm was merged, also in a rebuild', function () {
    app(ManualEntry::class)->addFact($this->admin, $this->b, ['label' => 'Person', 'name' => 'Bas de Kort'], 'LIKES', ['label' => 'Genre', 'name' => 'Jazz']);
    $survivor = unlinkNode($this->b, 'Bas de Kort');
    app(NodeMerge::class)->merge($this->admin, $this->b, $survivor, $this->bas->node_b_id);
    $before = linkEdges();

    app(GraphRebuilder::class)->rebuild($this->a);

    expect($before)->toHaveCount(1)
        ->and($before[0])->toContain("|{$survivor}|")
        ->and(linkEdges())->toBe($before);
});
