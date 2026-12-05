<?php

use App\Models\Realm;
use App\Models\RealmLink;
use App\Models\SameAsProposal;
use App\Models\User;
use App\RealmLinks\ProposeSameAs;
use App\RealmLinks\RealmLinker;
use App\RealmLinks\RealmLinkRefused;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

/**
 * Put a node with the label, name and aliases into the realm's graph.
 *
 * @param list<string> $aliases
 */
function linkNode(Realm $realm, string $label, string $id, string $name, array $aliases = []): void
{
    test()->graph()->run(
        "CREATE (n:`{$label}` {id: \$id, realm_id: \$realmId, name: \$name, aliases: \$aliases})",
        ['id' => $id, 'realmId' => $realm->id, 'name' => $name, 'aliases' => $aliases],
    );
}

/**
 * The proposed pairs of the link as "nodeA=nodeB".
 *
 * @return list<string>
 */
function proposedPairs(RealmLink $link): array
{
    return $link->proposals()->orderBy('node_a_id')->orderBy('node_b_id')->get()->map(fn (SameAsProposal $p) => "{$p->node_a_id}={$p->node_b_id}")->all();
}

beforeEach(function () {
    $this->admin = User::factory()->create(['is_global_admin' => true]);
    $this->a = Realm::factory()->create();
    $this->b = Realm::factory()->create();
});

it('links two realms in id order and queues the SAME_AS proposals', function () {
    Queue::fake();

    $link = app(RealmLinker::class)->link($this->admin, $this->b, $this->a);

    expect($link->realm_a_id)->toBe($this->a->id)
        ->and($link->realm_b_id)->toBe($this->b->id)
        ->and($link->linked_by)->toBe($this->admin->id)
        ->and($link->isActive())->toBeTrue();
    Queue::assertPushed(ProposeSameAs::class, fn (ProposeSameAs $job) => $job->realmLinkId === $link->id);
});

it('refuses anyone but a global admin, also a realm admin of both realms', function () {
    $realmAdmin = User::factory()->create();
    app(MembershipManager::class)->add($realmAdmin, $this->a, RealmRole::RealmAdmin);
    app(MembershipManager::class)->add($realmAdmin, $this->b, RealmRole::RealmAdmin);

    app(RealmLinker::class)->link($realmAdmin->refresh(), $this->a, $this->b);
})->throws(AuthorizationException::class);

it('refuses linking realms that are already actively linked', function () {
    Queue::fake();
    app(RealmLinker::class)->link($this->admin, $this->a, $this->b);

    app(RealmLinker::class)->link($this->admin, $this->b, $this->a);
})->throws(RealmLinkRefused::class);

it('refuses linking a realm to itself', function () {
    app(RealmLinker::class)->link($this->admin, $this->a, $this->a);
})->throws(RealmLinkRefused::class);

it('proposes one pair per node pair of the same label with an equal normalised name or a shared alias', function () {
    linkNode($this->a, 'Person', 'a-bas', 'Bas');
    linkNode($this->b, 'Person', 'b-bas', ' bas ');
    linkNode($this->a, 'Person', 'a-jan', 'Jan', ['dad']);
    linkNode($this->b, 'Person', 'b-pa', 'Johannes', ['Dad']);
    linkNode($this->b, 'Place', 'b-jan', 'Jan');
    linkNode($this->a, 'Person', 'a-eva', 'Eva');
    linkNode($this->b, 'Person', 'b-ewa', 'Ewa');

    $link = app(RealmLinker::class)->link($this->admin, $this->a, $this->b);

    expect(proposedPairs($link))->toBe(['a-bas=b-bas', 'a-jan=b-pa']);

    $bas = $link->proposals()->where('node_a_id', 'a-bas')->first();
    expect($bas->only(['label', 'name_a', 'name_b', 'status']))->toBe(['label' => 'Person', 'name_a' => 'Bas', 'name_b' => ' bas ', 'status' => 'open']);
});

it('never pairs nodes of a third realm or Note nodes', function () {
    $c = Realm::factory()->create();
    linkNode($this->a, 'Person', 'a-bas', 'Bas');
    linkNode($c, 'Person', 'c-bas', 'Bas');
    $this->graph()->run("CREATE (:Note {id: 'n-1', realm_id: \$realmId, name: 'Bas'})", ['realmId' => $this->b->id]);

    $link = app(RealmLinker::class)->link($this->admin, $this->a, $this->b);

    expect(proposedPairs($link))->toBe([]);
});

it('skips pairs a proposal of an earlier link of the same realms already decided', function () {
    linkNode($this->a, 'Person', 'a-bas', 'Bas');
    linkNode($this->b, 'Person', 'b-bas', 'Bas');
    linkNode($this->a, 'Person', 'a-eva', 'Eva');
    linkNode($this->b, 'Person', 'b-eva', 'Eva');
    $old = RealmLink::create(['realm_a_id' => $this->a->id, 'realm_b_id' => $this->b->id, 'linked_by' => $this->admin->id, 'linked_at' => now(), 'unlinked_by' => $this->admin->id, 'unlinked_at' => now()]);
    SameAsProposal::create(['realm_link_id' => $old->id, 'node_a_id' => 'a-bas', 'node_b_id' => 'b-bas', 'label' => 'Person', 'name_a' => 'Bas', 'name_b' => 'Bas', 'status' => SameAsProposal::REJECTED]);
    SameAsProposal::create(['realm_link_id' => $old->id, 'node_a_id' => 'a-eva', 'node_b_id' => 'b-eva', 'label' => 'Person', 'name_a' => 'Eva', 'name_b' => 'Eva']);

    $link = app(RealmLinker::class)->link($this->admin, $this->a, $this->b);

    expect(proposedPairs($link))->toBe(['a-eva=b-eva']);
});

it('proposes a pair whose names are longer than 255 characters', function () {
    $title = str_repeat('A very long title ', 20);
    linkNode($this->a, 'Work', 'a-work', $title);
    linkNode($this->b, 'Work', 'b-work', $title);

    $link = app(RealmLinker::class)->link($this->admin, $this->a, $this->b);

    expect(proposedPairs($link))->toBe(['a-work=b-work'])
        ->and($link->proposals()->first()->name_a)->toBe($title);
});

it('proposes each pair once when the job runs again', function () {
    linkNode($this->a, 'Person', 'a-bas', 'Bas');
    linkNode($this->b, 'Person', 'b-bas', 'Bas');
    $link = app(RealmLinker::class)->link($this->admin, $this->a, $this->b);

    ProposeSameAs::dispatchSync($link->id);

    expect(proposedPairs($link))->toBe(['a-bas=b-bas']);
});

it('proposes nothing for a link that was unlinked before the job ran', function () {
    linkNode($this->a, 'Person', 'a-bas', 'Bas');
    linkNode($this->b, 'Person', 'b-bas', 'Bas');
    $link = RealmLink::create(['realm_a_id' => $this->a->id, 'realm_b_id' => $this->b->id, 'linked_by' => $this->admin->id, 'linked_at' => now(), 'unlinked_by' => $this->admin->id, 'unlinked_at' => now()]);

    ProposeSameAs::dispatchSync($link->id);

    expect(proposedPairs($link))->toBe([]);
});
