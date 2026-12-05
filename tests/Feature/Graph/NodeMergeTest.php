<?php

use App\Graph\EdgeWrite;
use Carbon\CarbonImmutable;
use App\Graph\GraphAmendments;
use App\Graph\GraphAmendmentKind;
use App\Graph\GraphRebuilder;
use App\Graph\GraphWrite;
use App\Graph\GraphWriter;
use App\Graph\Provenance;
use App\Graph\GraphWriteRefused;
use App\Graph\ManualEntry;
use App\Graph\NodeMerge;
use App\Models\GraphAmendment;
use App\Models\MembershipEvent;
use App\Models\NodeRedirect;
use App\Models\Note;
use App\Models\NoteFact;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Realms\ActiveRealmSwitcher;
use App\Realms\MembershipAction;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    $this->admin = User::factory()->create();
    $this->realm = Realm::factory()->create();
    app(MembershipManager::class)->add($this->admin, $this->realm, RealmRole::RealmAdmin);

    $entry = app(ManualEntry::class);
    $this->jan = $entry->addPerson($this->admin, $this->realm, 'Jan', ['dad'])->payload['nodes'][0]['id'];
    $this->jantje = $entry->addPerson($this->admin, $this->realm, 'Jantje', ['Jan de Vries'], 1950)->payload['nodes'][0]['id'];
    $this->eva = $entry->addPerson($this->admin, $this->realm, 'Eva')->payload['nodes'][0]['id'];
    $this->likes = $entry->addFact($this->admin, $this->realm, $this->jantje, 'LIKES', ['label' => 'Genre', 'name' => 'Trip-hop']);
    $this->parent = $entry->addFact($this->admin, $this->realm, $this->eva, 'PARENT_OF', $this->jantje);
});

/**
 * Every ontology edge of the realm as "type|from|to|id|source_note_id", sorted.
 *
 * @return list<string>
 */
function mergeEdges(int $realmId): array
{
    return collect(test()->graph()->run(
        'MATCH (a)-[r {realm_id: $r}]->(b) WHERE type(r) <> "MENTIONED_IN" RETURN type(r) AS t, a.id AS a, b.id AS b, r.id AS id, r.source_note_id AS n',
        ['r' => $realmId],
    ))->map(fn ($row) => implode('|', [$row->get('t'), $row->get('a'), $row->get('b'), $row->get('id'), $row->get('n')]))->sort()->values()->all();
}

/**
 * Hold the node lock of graph amendments on a second database connection, as a concurrent alias amendment of the node does, while the callback runs with a short lock timeout.
 */
function whileNodeLockHeld(string $nodeId, callable $callback): void
{
    config(['database.connections.concurrent' => config('database.connections.'.config('database.default'))]);
    $concurrent = DB::connection('concurrent');
    expect($concurrent->selectOne('SELECT pg_try_advisory_lock(hashtext(?)) AS locked', [GraphAmendments::nodeLock($nodeId)])->locked)->toBeTrue();
    DB::statement("SET lock_timeout = '200ms'");

    try {
        $callback();
    } finally {
        $concurrent->select('SELECT pg_advisory_unlock_all()');
        DB::purge('concurrent');
    }
}

it('waits for a concurrent alias amendment of either node before it reads the names to merge', function (string $locked) {
    whileNodeLockHeld($this->{$locked}, fn () => expect(fn () => app(NodeMerge::class)->merge($this->admin, $this->realm, $this->jan, $this->jantje))
        ->toThrow(QueryException::class, 'lock timeout'));

    expect($this->graph()->run('MATCH (n {id: $id}) RETURN count(n) AS c', ['id' => $this->jantje])->first()->get('c'))->toBe(1);
})->with(['the survivor' => 'jan', 'the removed node' => 'jantje']);

it('makes an alias amendment wait for the lock a merge of its node takes', function () {
    whileNodeLockHeld($this->jantje, fn () => expect(fn () => app(GraphAmendments::class)->alias($this->admin, $this->realm, $this->jantje, ['JdV']))
        ->toThrow(QueryException::class, 'lock timeout'));
});

it('makes an alias amendment of a merged-away node wait for the lock of its survivor', function () {
    $merge = GraphAmendment::create(['realm_id' => $this->realm->id, 'kind' => GraphAmendmentKind::Alias, 'node_ids' => [$this->jan, 'merged-away'], 'payload' => ['names' => []], 'actor_id' => $this->admin->id]);
    NodeRedirect::create(['realm_id' => $this->realm->id, 'from_id' => 'merged-away', 'to_id' => $this->jan, 'amendment_id' => $merge->id]);

    whileNodeLockHeld($this->jan, fn () => expect(fn () => app(GraphAmendments::class)->alias($this->admin, $this->realm, 'merged-away', ['JdV']))
        ->toThrow(QueryException::class, 'lock timeout'));
});

it('moves every edge of the removed node onto the survivor with its id and provenance and deletes the removed node', function () {
    $before = mergeEdges($this->realm->id);

    app(NodeMerge::class)->merge($this->admin, $this->realm, $this->jan, $this->jantje);

    $expected = collect($before)->map(fn (string $edge) => str_replace($this->jantje, $this->jan, $edge))->sort()->values()->all();

    expect(mergeEdges($this->realm->id))->toBe($expected)
        ->and(implode("\n", $expected))->toContain($this->likes->note_id)->toContain($this->parent->note_id)
        ->and($this->graph()->run('MATCH (n {id: $id}) RETURN count(n) AS c', ['id' => $this->jantje])->first()->get('c'))->toBe(0);
});

it('keeps the survivor name, adds the removed names as aliases and fills only missing properties', function () {
    app(NodeMerge::class)->merge($this->admin, $this->realm, $this->jan, $this->jantje);

    $jan = $this->graph()->run('MATCH (n {id: $id}) RETURN n.name AS name, n.aliases AS aliases, n.birth_year AS year', ['id' => $this->jan])->first();

    expect($jan->get('name'))->toBe('Jan')
        ->and($jan->get('aliases')->toArray())->toBe(['dad', 'Jantje', 'Jan de Vries'])
        ->and($jan->get('year'))->toBe(1950);
});

it('records the redirect and an alias amendment with the removed names', function () {
    $amendment = app(NodeMerge::class)->merge($this->admin, $this->realm, $this->jan, $this->jantje);

    $redirect = NodeRedirect::query()->sole();

    expect($amendment->kind)->toBe(GraphAmendmentKind::Alias)
        ->and($amendment->node_ids)->toBe([$this->jan, $this->jantje])
        ->and($amendment->payload['names'])->toBe(['Jantje', 'Jan de Vries'])
        ->and($amendment->actor_id)->toBe($this->admin->id)
        ->and($redirect->realm_id)->toBe($this->realm->id)
        ->and($redirect->from_id)->toBe($this->jantje)
        ->and($redirect->to_id)->toBe($this->jan)
        ->and($redirect->amendment_id)->toBe($amendment->id);
});

it('mentions the survivor once in a note that mentioned both nodes', function () {
    $both = Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $this->admin->id]);
    $genre = $this->graph()->run('MATCH (g:Genre) RETURN g.id AS id')->first()->get('id');
    app(GraphWriter::class)->write(new GraphWrite(
        realmId: $this->realm->id,
        provenance: new Provenance(authorId: $both->author_id, visibility: $both->visibility, sourceNoteId: $both->id, confidence: 1.0, validFrom: $both->created_at),
        edges: [new EdgeWrite('LISTENS_TO', $this->jan, $genre), new EdgeWrite('LISTENS_TO', $this->jantje, $genre)],
    ));

    app(NodeMerge::class)->merge($this->admin, $this->realm, $this->jan, $this->jantje);

    expect($this->graph()->run('MATCH ({id: $id})-[m:MENTIONED_IN {source_note_id: $note}]->() RETURN count(m) AS c', ['id' => $this->jan, 'note' => $both->id])->first()->get('c'))->toBe(1)
        ->and($this->graph()->run('MATCH ({id: $id})-[m:MENTIONED_IN {source_note_id: $note}]->() RETURN count(m) AS c', ['id' => $this->jan, 'note' => $this->likes->note_id])->first()->get('c'))->toBe(1);
});

it('lets a global admin merge', function () {
    $global = User::factory()->create(['is_global_admin' => true]);

    app(NodeMerge::class)->merge($global, $this->realm, $this->jan, $this->jantje);

    expect(NodeRedirect::query()->count())->toBe(1);
});

it('refuses everyone but realm admins and global admins', function (RealmRole $role) {
    $member = User::factory()->create();
    app(MembershipManager::class)->add($member, $this->realm, $role);

    expect(fn () => app(NodeMerge::class)->merge($member, $this->realm, $this->jan, $this->jantje))->toThrow(AuthorizationException::class);

    expect(NodeRedirect::query()->count())->toBe(0)
        ->and(GraphAmendment::query()->count())->toBe(0);
})->with([RealmRole::Contributor, RealmRole::ReaderAll, RealmRole::ReaderOwn]);

it('refuses to merge a node into itself', function () {
    expect(fn () => app(NodeMerge::class)->merge($this->admin, $this->realm, $this->jan, $this->jan))->toThrow(GraphWriteRefused::class);
});

it('refuses to merge nodes of another label', function () {
    $genre = $this->graph()->run('MATCH (g:Genre) RETURN g.id AS id')->first()->get('id');

    expect(fn () => app(NodeMerge::class)->merge($this->admin, $this->realm, $this->jan, $genre))->toThrow(GraphWriteRefused::class);

    expect(NodeRedirect::query()->count())->toBe(0);
});

it('refuses to merge two nodes that share an edge, since the edge would point at its own node', function () {
    $before = mergeEdges($this->realm->id);

    expect(fn () => app(NodeMerge::class)->merge($this->admin, $this->realm, $this->eva, $this->jantje))->toThrow(GraphWriteRefused::class);

    expect(mergeEdges($this->realm->id))->toBe($before)
        ->and(NodeRedirect::query()->count())->toBe(0)
        ->and($this->graph()->run('MATCH (n {id: $id}) RETURN count(n) AS c', ['id' => $this->jantje])->first()->get('c'))->toBe(1);
});

it('merges two nodes whose only shared edge is closed, keeping it as a closed self-loop that a rebuild gives again', function () {
    $edgeId = $this->graph()->run('MATCH ({id: $eva})-[r:PARENT_OF]->({id: $jantje}) RETURN r.id AS id', ['eva' => $this->eva, 'jantje' => $this->jantje])->first()->get('id');
    app(GraphAmendments::class)->close($this->admin, $this->realm, $edgeId, CarbonImmutable::parse('2099-01-01T00:00:00Z'));

    app(NodeMerge::class)->merge($this->admin, $this->realm, $this->eva, $this->jantje);

    $before = mergedGraph($this->realm->id);
    app(GraphRebuilder::class)->rebuild($this->realm);

    expect(mergedGraph($this->realm->id))->toBe($before)
        ->and($before['edges'])->toContain("PARENT_OF|{$this->eva}|{$this->eva}|{$edgeId}|{$this->parent->note_id}|2099-01-01T00:00:00Z")
        ->and(implode("\n", $before['nodes']))->not->toContain("|{$this->jantje}|");
});

it('refuses to merge a node of another realm or an unknown node', function () {
    $other = Realm::factory()->create();
    app(MembershipManager::class)->add($this->admin, $other, RealmRole::RealmAdmin);
    $piet = app(ManualEntry::class)->addPerson($this->admin, $other, 'Piet')->payload['nodes'][0]['id'];

    expect(fn () => app(NodeMerge::class)->merge($this->admin, $this->realm, $this->jan, $piet))->toThrow(GraphWriteRefused::class)
        ->and(fn () => app(NodeMerge::class)->merge($this->admin, $this->realm, $piet, $this->jan))->toThrow(GraphWriteRefused::class)
        ->and(fn () => app(NodeMerge::class)->merge($this->admin, $this->realm, $this->jan, 'no-such-node'))->toThrow(GraphWriteRefused::class);

    expect(NodeRedirect::query()->count())->toBe(0)
        ->and($this->graph()->run('MATCH (n {id: $id}) RETURN count(n) AS c', ['id' => $piet])->first()->get('c'))->toBe(1);
});

it('moves the member link of the removed node to the survivor and logs it', function () {
    $member = User::factory()->create();
    $membership = app(MembershipManager::class)->add($member, $this->realm, RealmRole::Contributor);
    RealmMembership::whereKey($membership->id)->update(['person_node_id' => $this->jantje]);

    app(NodeMerge::class)->merge($this->admin, $this->realm, $this->jan, $this->jantje);

    $event = MembershipEvent::query()->where('action', MembershipAction::PersonLinked->value)->sole();

    expect(RealmMembership::find($membership->id)->person_node_id)->toBe($this->jan)
        ->and($event->actor_id)->toBe($this->admin->id)
        ->and($event->subject_id)->toBe($member->id)
        ->and($event->old_person_node_id)->toBe($this->jantje)
        ->and($event->new_person_node_id)->toBe($this->jan);
});

it('refuses to merge two persons that are both linked to a member', function () {
    foreach ([$this->jan, $this->jantje] as $node) {
        $membership = app(MembershipManager::class)->add(User::factory()->create(), $this->realm, RealmRole::Contributor);
        RealmMembership::whereKey($membership->id)->update(['person_node_id' => $node]);
    }

    expect(fn () => app(NodeMerge::class)->merge($this->admin, $this->realm, $this->jan, $this->jantje))->toThrow(GraphWriteRefused::class);

    expect(NodeRedirect::query()->count())->toBe(0)
        ->and($this->graph()->run('MATCH ()-[r:PARENT_OF]->(b) RETURN b.id AS id')->first()->get('id'))->toBe($this->jantje);
});

/**
 * Every node of the realm but notes as "label|id|name|aliases|birth_year" and every edge with mentions as "type|from|to|id|source_note_id|valid_to", sorted.
 *
 * @return array{nodes: list<string>, edges: list<string>}
 */
function mergedGraph(int $realmId): array
{
    $nodes = collect(test()->graph()->run(
        'MATCH (n {realm_id: $r}) WHERE NOT n:Note RETURN labels(n)[0] AS l, n.id AS id, coalesce(n.name, n.title) AS name, coalesce(n.aliases, []) AS aliases, n.birth_year AS year',
        ['r' => $realmId],
    ))->map(fn ($row) => implode('|', [$row->get('l'), $row->get('id'), $row->get('name'), implode(',', $row->get('aliases')->toArray()), $row->get('year') ?? '']))->sort()->values()->all();

    $edges = collect(test()->graph()->run(
        'MATCH (a)-[r {realm_id: $r}]->(b) RETURN type(r) AS t, a.id AS a, b.id AS b, r.id AS id, r.source_note_id AS n, toString(r.valid_to) AS vt',
        ['r' => $realmId],
    ))->map(fn ($row) => implode('|', [$row->get('t'), $row->get('a'), $row->get('b'), $row->get('id'), $row->get('n'), $row->get('vt') ?? '']))->sort()->values()->all();

    return ['nodes' => $nodes, 'edges' => $edges];
}

it('gives the same graph after a rebuild, also for a fact written after the merge that names the removed node', function () {
    app(NodeMerge::class)->merge($this->admin, $this->realm, $this->jan, $this->jantje);

    $note = Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $this->admin->id]);
    $genre = $this->graph()->run('MATCH (g:Genre) RETURN g.id AS id')->first()->get('id');
    $payload = ['nodes' => [], 'edges' => [['type' => 'LISTENS_TO', 'from' => $this->jantje, 'to' => $genre]]];
    NoteFact::create(['note_id' => $note->id, 'realm_id' => $this->realm->id, 'payload' => $payload]);
    app(GraphWriter::class)->write(new GraphWrite(
        realmId: $this->realm->id,
        provenance: new Provenance(authorId: $note->author_id, visibility: $note->visibility, sourceNoteId: $note->id, confidence: 1.0, validFrom: $note->created_at),
        edges: [new EdgeWrite('LISTENS_TO', $this->jantje, $genre)],
    ));

    $before = mergedGraph($this->realm->id);

    app(GraphRebuilder::class)->rebuild($this->realm);

    expect(mergedGraph($this->realm->id))->toBe($before)
        ->and(implode("\n", $before['edges']))->toContain("LISTENS_TO|{$this->jan}|{$genre}|")->not->toContain($this->jantje.'|')
        ->and(implode("\n", $before['nodes']))->toContain("Person|{$this->jan}|Jan|dad,Jantje,Jan de Vries|1950")->not->toContain("|{$this->jantje}|");
});

it('reads the redirects of the realm once in a rebuild instead of once per write', function () {
    app(NodeMerge::class)->merge($this->admin, $this->realm, $this->jan, $this->jantje);
    app(ManualEntry::class)->addFact($this->admin, $this->realm, $this->jan, 'LISTENS_TO', ['label' => 'Genre', 'name' => 'Dub']);
    $queries = 0;
    DB::listen(function ($query) use (&$queries) {
        if (str_contains($query->sql, 'node_redirects')) {
            $queries++;
        }
    });

    $before = mergedGraph($this->realm->id);
    app(GraphRebuilder::class)->rebuild($this->realm);

    expect($queries)->toBe(1)
        ->and(mergedGraph($this->realm->id))->toBe($before);
});

it('merges a node that has no property the survivor lacks', function () {
    $jansen = app(ManualEntry::class)->addPerson($this->admin, $this->realm, 'Jan Jansen')->payload['nodes'][0]['id'];

    app(NodeMerge::class)->merge($this->admin, $this->realm, $this->jantje, $jansen);

    expect($this->graph()->run('MATCH (n {id: $id}) RETURN count(n) AS c', ['id' => $jansen])->first()->get('c'))->toBe(0);
});

it('merges through the merge action for a realm admin in the active realm', function () {
    app(ActiveRealmSwitcher::class)->switch($this->admin, $this->realm);

    $this->actingAs($this->admin->refresh())
        ->from(route('graph.people'))
        ->post(route('graph.nodes.merge', $this->jan), ['removed' => $this->jantje])
        ->assertRedirect(route('graph.people'))
        ->assertSessionHas('status');

    expect(NodeRedirect::query()->sole()->to_id)->toBe($this->jan);
});

it('gives 403 on the merge action to everyone but admins', function () {
    $member = User::factory()->create();
    app(MembershipManager::class)->add($member, $this->realm, RealmRole::Contributor);
    app(ActiveRealmSwitcher::class)->switch($member, $this->realm);

    $this->actingAs($member->refresh())->post(route('graph.nodes.merge', $this->jan), ['removed' => $this->jantje])->assertForbidden();

    expect(NodeRedirect::query()->count())->toBe(0);
});

it('sends a refused merge back with the reason', function () {
    app(ActiveRealmSwitcher::class)->switch($this->admin, $this->realm);

    $this->actingAs($this->admin->refresh())
        ->from(route('graph.people'))
        ->post(route('graph.nodes.merge', $this->jan), ['removed' => $this->jan])
        ->assertRedirect(route('graph.people'))
        ->assertSessionHasErrors('removed');
});
