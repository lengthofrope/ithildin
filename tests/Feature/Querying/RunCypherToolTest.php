<?php

use App\Models\Realm;
use App\Models\User;
use App\Querying\ToolContext;
use App\Querying\Tools\RunCypher;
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
