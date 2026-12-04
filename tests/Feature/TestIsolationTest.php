<?php

use Illuminate\Support\Facades\DB;

test('the suite runs against the throwaway test databases', function () {
    expect(config('database.default'))->toBe('pgsql')
        ->and(config('database.connections.pgsql.database'))->toBe(env('DB_TEST_DATABASE', 'ithildin_test'))
        ->and(config('ithildin.neo4j.uri'))->toBe('bolt://neo4j-test:7687');

    expect(DB::scalar('select current_database()'))->toBe(config('database.connections.pgsql.database'));
});

test('the test credentials cannot connect to the development database', function () {
    $connection = config('database.connections.pgsql');
    $developmentDatabase = env('DB_DEVELOPMENT_DATABASE', 'ithildin');

    expect($developmentDatabase)->not->toBe($connection['database']);

    $connect = fn () => new PDO(
        sprintf('pgsql:host=%s;port=%s;dbname=%s', $connection['host'], $connection['port'], $developmentDatabase),
        $connection['username'],
        $connection['password'],
    );

    expect($connect)->toThrow(PDOException::class, 'permission denied');
});

test('the development Neo4j and Redis hosts are not reachable from the test run', function () {
    expect(gethostbyname('neo4j'))->toBe('neo4j')
        ->and(gethostbyname('redis'))->toBe('redis');
});
