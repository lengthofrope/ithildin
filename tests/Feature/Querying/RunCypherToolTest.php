<?php

use App\Models\Realm;
use App\Models\User;
use App\Querying\ToolContext;
use App\Querying\Tools\RunCypher;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

/**
 * A global admin's context in a fresh realm.
 */
function adminToolContext(): ToolContext
{
    return new ToolContext(User::factory()->create(['is_global_admin' => true]), Realm::factory()->create());
}

/**
 * Decode a tool payload.
 *
 * @return array<string, mixed>
 */
function runCypherPayload(string $payload): array
{
    return json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
}

it('describes itself as run_cypher with a required query', function () {
    $tool = app(RunCypher::class);

    expect($tool->name())->toBe('run_cypher')
        ->and($tool->description())->not->toBeEmpty()
        ->and($tool->parameters()['required'])->toBe(['query'])
        ->and($tool->parameters()['properties']['query']['type'])->toBe('string');
});

it('returns the columns and rows of a read query', function () {
    $this->graph()->run('UNWIND range(1, 3) AS i CREATE (:Probe {n: i})');

    $result = app(RunCypher::class)->run(adminToolContext(), ['query' => 'MATCH (p:Probe) RETURN p.n AS n ORDER BY n']);

    expect($result->error)->toBeFalse()
        ->and(runCypherPayload($result->payload))->toBe(['columns' => ['n'], 'rows' => [[1], [2], [3]]]);
});

it('cuts the rows at 100 and says so', function () {
    $this->graph()->run('UNWIND range(1, 150) AS i CREATE (:Probe {n: i})');

    $result = app(RunCypher::class)->run(adminToolContext(), ['query' => 'MATCH (p:Probe) RETURN p.n AS n ORDER BY n']);
    $payload = runCypherPayload($result->payload);

    expect(RunCypher::ROW_LIMIT)->toBe(100)
        ->and($payload['rows'])->toHaveCount(100)
        ->and($payload['rows'][99])->toBe([100])
        ->and($payload['note'])->toBe('cut at 100 rows');
});

it('refuses a missing query with an error naming the field', function () {
    $result = app(RunCypher::class)->run(adminToolContext(), []);

    expect($result->error)->toBeTrue()->and($result->payload)->toContain('query');
});

it('refuses a caller who is not a global admin and runs no query', function (?RealmRole $role) {
    $realm = Realm::factory()->create();
    $user = User::factory()->create(['is_global_admin' => false]);
    if ($role !== null) {
        app(MembershipManager::class)->add($user, $realm, $role);
    }

    $result = app(RunCypher::class)->run(new ToolContext($user, $realm), ['query' => 'MATCH (n RETURN n']);

    expect($result->error)->toBeTrue()
        ->and($result->payload)->toContain('global admins')
        ->and($result->payload)->not->toContain('refused:');
})->with([
    'realm admin' => [RealmRole::RealmAdmin],
    'contributor' => [RealmRole::Contributor],
    'reader_all' => [RealmRole::ReaderAll],
    'reader_own' => [RealmRole::ReaderOwn],
    'non-member' => [null],
]);

it('returns an error result for a write query and leaves the graph unchanged', function (string $query) {
    $this->graph()->run('CREATE (:Probe {n: 1})');

    $result = app(RunCypher::class)->run(adminToolContext(), ['query' => $query]);

    $count = $this->graph()->run('MATCH (n) RETURN count(n) AS c')->first()->get('c');
    $n = $this->graph()->run('MATCH (p:Probe) RETURN p.n AS n')->first()->get('n');
    expect($result->error)->toBeTrue()
        ->and($result->payload)->toContain('refused')
        ->and($count)->toBe(1)
        ->and($n)->toBe(1);
})->with([
    'create' => 'CREATE (:Evil) RETURN 1',
    'merge' => 'MERGE (:Evil {id: 1}) RETURN 1',
    'delete' => 'MATCH (p:Probe) DETACH DELETE p',
    'set' => 'MATCH (p:Probe) SET p.n = 2 RETURN p.n',
    'writing apoc procedure' => "CALL apoc.create.node(['Evil'], {})",
]);

/**
 * Two people who like an artist in the context realm, a look-alike pair in another realm, and a note node.
 */
function seedCitableGraph(int $realmId, int $otherRealmId): void
{
    test()->graph()->run(
        "CREATE (p:Person {id: 'p-1', realm_id: \$realm, name: 'Bas'})-[:LIKES {id: 'e-1', realm_id: \$realm, origin: 'enrichment', source_note_id: 'n-1', valid_from: datetime('2026-01-01T00:00:00Z')}]->(a:Artist {id: 'a-1', realm_id: \$realm, name: 'Portishead'})
        CREATE (p)-[:MENTIONED_IN {id: 'm-1', realm_id: \$realm, source_note_id: 'n-1', valid_from: datetime('2026-01-01T00:00:00Z')}]->(:Note {id: 'n-1', realm_id: \$realm})
        CREATE (:Person {id: 'p-9', realm_id: \$other, name: 'Eve'})-[:LIKES {id: 'e-9', realm_id: \$other, source_note_id: 'n-9', valid_from: datetime('2026-01-01T00:00:00Z')}]->(:Artist {id: 'a-9', realm_id: \$other, name: 'Massive Attack'})",
        ['realm' => $realmId, 'other' => $otherRealmId],
    );
}

it('makes nodes and relationships of the context realm citable and skips other realms', function () {
    $context = adminToolContext();
    $other = Realm::factory()->create();
    seedCitableGraph($context->realm->id, $other->id);

    $result = app(RunCypher::class)->run($context, ['query' => 'MATCH (p:Person)-[r:LIKES]->(a) RETURN p, r, a ORDER BY p.id']);

    expect($result->error)->toBeFalse()
        ->and($result->nodes)->toBe([
            ['id' => 'p-1', 'label' => 'Person', 'name' => 'Bas', 'origin' => 'user'],
            ['id' => 'a-1', 'label' => 'Artist', 'name' => 'Portishead', 'origin' => 'user'],
        ])
        ->and($result->edges)->toHaveCount(1)
        ->and($result->edges[0])->toMatchArray([
            'id' => 'e-1',
            'type' => 'LIKES',
            'origin' => 'enrichment',
            'source_note_id' => 'n-1',
            'valid_to' => null,
        ])
        ->and($result->edges[0]['valid_from'])->toStartWith('2026-01-01T00:00:00')
        ->and($result->notes)->toBe([]);
});

it('finds citable items inside lists and paths once each, and does not cite note nodes', function () {
    $context = adminToolContext();
    seedCitableGraph($context->realm->id, Realm::factory()->create()->id);

    $result = app(RunCypher::class)->run($context, [
        'query' => "MATCH path = (:Note)<-[:MENTIONED_IN]-(p:Person {id: 'p-1'})-[:LIKES]->(a) RETURN path, collect(p) AS people, [a, a] AS twice",
    ]);

    expect(array_column($result->nodes, 'id'))->toEqualCanonicalizing(['p-1', 'a-1'])
        ->and(array_column($result->edges, 'id'))->toEqualCanonicalizing(['e-1', 'm-1']);
});

it('cites nothing for plain values', function () {
    $context = adminToolContext();
    seedCitableGraph($context->realm->id, Realm::factory()->create()->id);

    $result = app(RunCypher::class)->run($context, ['query' => 'MATCH (p:Person) RETURN p.id AS id, p.realm_id AS realm']);

    expect([$result->nodes, $result->edges, $result->notes])->toBe([[], [], []]);
});

it('keeps the row limit note when the payload is also cut at the character limit', function () {
    config(['ithildin.agent.max_tool_result_chars' => 200]);
    $this->graph()->run('UNWIND range(1, 150) AS i CREATE (:Probe {n: i})');

    $result = app(RunCypher::class)->run(adminToolContext(), ['query' => 'MATCH (p:Probe) RETURN p.n AS n']);

    expect($result->truncated)->toBeTrue()->and($result->payload)->toContain('cut at 100 rows');
});

it('does not cite withdrawn or cross-realm relationships, which the permission filter hides even from admins', function () {
    $context = adminToolContext();
    $linked = Realm::factory()->create();
    $this->graph()->run(
        "CREATE (p:Person {id: 'p-1', realm_id: \$realm, name: 'Bas'})
        CREATE (p)-[:LIKES {id: 'e-w', realm_id: \$realm, withdrawn_at: datetime('2026-02-01T00:00:00Z')}]->(:Artist {id: 'a-1', realm_id: \$realm, name: 'Portishead'})
        CREATE (p)-[:SAME_AS {id: 'e-s', realm_id: \$realm, linked_realm_id: \$linked}]->(:Person {id: 'p-2', realm_id: \$linked, name: 'Bas'})",
        ['realm' => $context->realm->id, 'linked' => $linked->id],
    );

    $result = app(RunCypher::class)->run($context, ['query' => "MATCH (:Person {id: 'p-1'})-[r]->() RETURN r"]);

    expect($result->error)->toBeFalse()->and($result->edges)->toBe([]);
});

it('refuses a global admin without running a query when the realm query model is on an external provider', function () {
    require_once __DIR__.'/../../Fixtures/querying/agent.php';
    $context = adminToolContext();
    agentQueryModel($context->realm, 'eu');

    $result = app(RunCypher::class)->run($context, ['query' => 'THIS IS NOT CYPHER']);

    expect($result->error)->toBeTrue()
        ->and(runCypherPayload($result->payload)['error'])->toContain('local');
});
