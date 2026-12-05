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
