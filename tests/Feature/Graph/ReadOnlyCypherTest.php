<?php

use App\Graph\CypherRefused;
use App\Graph\ReadOnlyCypher;
use Tests\Support\RefreshesGraph;

uses(RefreshesGraph::class);

it('returns the rows of a read query', function () {
    $this->graph()->run('UNWIND range(1, 3) AS i CREATE (:Probe {n: i})');

    $result = app(ReadOnlyCypher::class)->run('MATCH (p:Probe) RETURN p.n AS n ORDER BY n');

    expect($result->columns)->toBe(['n'])
        ->and($result->rows)->toBe([[1], [2], [3]])
        ->and($result->truncated)->toBeFalse();
});

it('cuts the rows off at the limit and flags it', function () {
    $this->graph()->run('UNWIND range(1, 10) AS i CREATE (:Probe {n: i})');

    $result = app(ReadOnlyCypher::class)->run('MATCH (p:Probe) RETURN p.n AS n ORDER BY n', 4);

    expect($result->rows)->toHaveCount(4)->and($result->truncated)->toBeTrue();
});

it('does not flag a result that exactly fits the limit', function () {
    $this->graph()->run('UNWIND range(1, 4) AS i CREATE (:Probe {n: i})');

    $result = app(ReadOnlyCypher::class)->run('MATCH (p:Probe) RETURN p.n AS n', 4);

    expect($result->rows)->toHaveCount(4)->and($result->truncated)->toBeFalse();
});

it('refuses write queries and leaves the graph unchanged', function (string $cypher) {
    $this->graph()->run('CREATE (:Probe {n: 1})');

    expect(fn () => app(ReadOnlyCypher::class)->run($cypher))->toThrow(CypherRefused::class);

    $count = $this->graph()->run('MATCH (n) RETURN count(n) AS c')->first()->get('c');
    $n = $this->graph()->run('MATCH (p:Probe) RETURN p.n AS n')->first()->get('n');
    expect($count)->toBe(1)->and($n)->toBe(1);
})->with([
    'create' => 'CREATE (:Evil) RETURN 1',
    'merge' => 'MERGE (:Evil {id: 1}) RETURN 1',
    'set' => 'MATCH (p:Probe) SET p.n = 2 RETURN p.n',
    'delete' => 'MATCH (p:Probe) DETACH DELETE p',
    'write procedure' => "CALL apoc.create.node(['Evil'], {})",
    'out-of-transaction procedure' => "CALL apoc.periodic.iterate('RETURN 1 AS x', 'CREATE (:Evil)', {})",
    'load csv' => "LOAD CSV FROM 'file:///x.csv' AS row RETURN row",
]);

it('allows an allow-listed procedure', function () {
    $this->graph()->run('CREATE (:Probe {n: 1})');

    $result = app(ReadOnlyCypher::class)->run('CALL db.labels() YIELD label RETURN label');

    expect($result->rows)->toBe([['Probe']]);
});

it('prints temporal values as ISO strings', function () {
    $result = app(ReadOnlyCypher::class)->run("RETURN date('2026-12-05') AS d, datetime('2026-12-05T10:30:00Z') AS dt");

    expect($result->rows[0][0])->toBe('2026-12-05')
        ->and($result->rows[0][1])->toStartWith('2026-12-05T10:30:00');
});

it('refuses invalid cypher with the server message', function () {
    expect(fn () => app(ReadOnlyCypher::class)->run('MATCH (n RETURN n'))
        ->toThrow(CypherRefused::class);
});

it('keeps the server message of a runtime error', function () {
    expect(fn () => app(ReadOnlyCypher::class)->run('UNWIND [1, 0] AS x RETURN 1 / x AS y'))
        ->toThrow(CypherRefused::class, '/ by zero');
});
