<?php

use App\Graph\Neo4jConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

test('the health endpoint is healthy when PostgreSQL, Redis and Neo4j answer', function () {
    $this->get('/up')->assertOk();
});

test('the health endpoint fails when Neo4j does not answer', function () {
    config()->set('ithildin.neo4j.uri', 'bolt://neo4j-test:1');
    app()->forgetInstance(Neo4jConnection::class);

    $this->get('/up')->assertServerError();
});

test('the health endpoint fails when Redis does not answer', function () {
    config()->set('database.redis.default.port', 1);
    Redis::purge();

    $this->get('/up')->assertServerError();
});

test('the health endpoint fails when PostgreSQL does not answer', function () {
    config()->set('database.connections.pgsql.port', 1);
    DB::purge('pgsql');

    $this->get('/up')->assertServerError();
});

test('the Neo4j connection answers a ping against the test instance', function () {
    expect(app(Neo4jConnection::class)->ping())->toBeTrue();
});
