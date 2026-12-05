<?php

use App\Graph\EdgeWrite;
use App\Graph\GraphAmendmentKind;
use App\Graph\GraphWrite;
use App\Graph\GraphWriter;
use App\Graph\GraphWriteRefused;
use App\Graph\NodeWrite;
use App\Graph\Provenance;
use App\Models\GraphAmendment;
use App\Models\NodeRedirect;
use App\Models\Realm;
use App\Notes\NoteVisibility;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

const REDIRECT_NOTE = '0193a6f0-0000-7000-8000-0000000000b1';

beforeEach(function () {
    $this->realm = Realm::factory()->create();
});

/**
 * Record that the node `from` of the realm now lives on as `to`.
 */
function redirectNode(int $realmId, string $from, string $to): NodeRedirect
{
    $amendment = GraphAmendment::create([
        'realm_id' => $realmId,
        'kind' => GraphAmendmentKind::Alias,
        'node_ids' => [$to, $from],
        'payload' => ['names' => []],
    ]);

    return NodeRedirect::create(['realm_id' => $realmId, 'from_id' => $from, 'to_id' => $to, 'amendment_id' => $amendment->id]);
}

/**
 * Write the nodes and edges from the test note into the realm.
 *
 * @param list<NodeWrite> $nodes
 * @param list<EdgeWrite> $edges
 */
function writeFromNote(int $realmId, array $nodes, array $edges = [], string $noteId = REDIRECT_NOTE): Provenance
{
    $provenance = new Provenance(authorId: 5, visibility: NoteVisibility::Shared, sourceNoteId: $noteId, confidence: 1.0, validFrom: CarbonImmutable::parse('2020-01-01T00:00:00Z'));
    app(GraphWriter::class)->write(new GraphWrite(realmId: $realmId, provenance: $provenance, nodes: $nodes, edges: $edges));

    return $provenance;
}

it('writes a node and the edges naming a redirected id onto the survivor, keeping the edge id of the named endpoints', function () {
    writeFromNote($this->realm->id, [new NodeWrite('Person', 'jan', ['name' => 'Jan'])]);
    redirectNode($this->realm->id, 'jantje', 'jan');

    $provenance = writeFromNote(
        $this->realm->id,
        [new NodeWrite('Person', 'jantje', ['name' => 'Jantje']), new NodeWrite('Genre', 'g-1', ['name' => 'Trip-hop'])],
        [new EdgeWrite('LIKES', 'jantje', 'g-1')],
        '0193a6f0-0000-7000-8000-0000000000b2',
    );

    $edge = $this->graph()->run('MATCH (a)-[r:LIKES]->(b) RETURN a.id AS from, b.id AS to, r.id AS id')->first();

    expect($this->graph()->run('MATCH (n {id: "jantje"}) RETURN count(n) AS c')->first()->get('c'))->toBe(0)
        ->and($edge->get('from'))->toBe('jan')
        ->and($edge->get('to'))->toBe('g-1')
        ->and($edge->get('id'))->toBe((new EdgeWrite('LIKES', 'jantje', 'g-1'))->id($this->realm->id, $provenance, 'LIKES'))
        ->and($this->graph()->run('MATCH (n {id: "jan"}) RETURN n.name AS name')->first()->get('name'))->toBe('Jan');
});

it('follows a chain of redirects', function () {
    writeFromNote($this->realm->id, [new NodeWrite('Person', 'jan', ['name' => 'Jan'])]);
    redirectNode($this->realm->id, 'jantje', 'jannes');
    redirectNode($this->realm->id, 'jannes', 'jan');

    writeFromNote($this->realm->id, [new NodeWrite('Genre', 'g-1', ['name' => 'Trip-hop'])], [new EdgeWrite('LIKES', 'jantje', 'g-1')], '0193a6f0-0000-7000-8000-0000000000b3');

    expect($this->graph()->run('MATCH (a)-[:LIKES]->() RETURN a.id AS id')->first()->get('id'))->toBe('jan')
        ->and($this->graph()->run('MATCH (n) WHERE n.id IN ["jantje", "jannes"] RETURN count(n) AS c')->first()->get('c'))->toBe(0);
});

it('refuses a write when the redirects of the realm form a loop', function () {
    redirectNode($this->realm->id, 'jantje', 'jannes');
    redirectNode($this->realm->id, 'jannes', 'jantje');

    expect(fn () => writeFromNote($this->realm->id, [new NodeWrite('Person', 'jantje', ['name' => 'Jantje'])]))->toThrow(GraphWriteRefused::class, 'form a loop');
});

it('lets a redirected node only fill the properties the survivor lacks', function () {
    writeFromNote($this->realm->id, [new NodeWrite('Person', 'jan', ['name' => 'Jan'])]);
    redirectNode($this->realm->id, 'jantje', 'jan');

    writeFromNote($this->realm->id, [new NodeWrite('Person', 'jantje', ['name' => 'Jantje', 'birth_year' => 1950])], [], '0193a6f0-0000-7000-8000-0000000000b4');

    $jan = $this->graph()->run('MATCH (n {id: "jan"}) RETURN n.name AS name, n.birth_year AS year')->first();

    expect($jan->get('name'))->toBe('Jan')->and($jan->get('year'))->toBe(1950);
});

it('creates the survivor from a redirected node when the graph lacks it', function () {
    redirectNode($this->realm->id, 'jantje', 'jan');

    writeFromNote($this->realm->id, [new NodeWrite('Person', 'jantje', ['name' => 'Jantje'])]);

    expect($this->graph()->run('MATCH (n:Person) RETURN collect(n.id) AS ids')->first()->get('ids')->toArray())->toBe(['jan']);
});

it('mentions the survivor once in the note when the write names both ids', function () {
    redirectNode($this->realm->id, 'jantje', 'jan');

    writeFromNote($this->realm->id, [new NodeWrite('Person', 'jan', ['name' => 'Jan']), new NodeWrite('Person', 'jantje', ['name' => 'Jantje'])]);

    expect($this->graph()->run('MATCH (:Person {id: "jan"})-[m:MENTIONED_IN]->(:Note) RETURN count(m) AS c')->first()->get('c'))->toBe(1)
        ->and($this->graph()->run('MATCH (n:Person {id: "jan"}) RETURN n.name AS name')->first()->get('name'))->toBe('Jan');
});

it('ignores the redirects of another realm', function () {
    $other = Realm::factory()->create();
    redirectNode($other->id, 'jantje', 'jan');

    writeFromNote($this->realm->id, [new NodeWrite('Person', 'jantje', ['name' => 'Jantje'])]);

    expect($this->graph()->run('MATCH (n:Person) RETURN collect(n.id) AS ids')->first()->get('ids')->toArray())->toBe(['jantje']);
});

it('allows one redirect per removed node and realm', function () {
    redirectNode($this->realm->id, 'jantje', 'jan');

    expect(fn () => redirectNode($this->realm->id, 'jantje', 'piet'))->toThrow(QueryException::class);
});
