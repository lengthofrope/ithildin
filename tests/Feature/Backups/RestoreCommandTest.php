<?php

use App\Graph\Neo4jConnection;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->backupDirectory = sys_get_temp_dir().'/ithildin-backups-'.bin2hex(random_bytes(4));
    File::makeDirectory($this->backupDirectory);
    config()->set('filesystems.disks.backups', ['driver' => 'local', 'root' => $this->backupDirectory]);
    config()->set('ithildin.backups.key', 'base64:'.base64_encode(random_bytes(32)));
    Storage::forgetDisk('backups');
    Artisan::call('migrate:fresh', ['--force' => true]);
    $this->graph = app(Neo4jConnection::class)->client();
    $this->graph->run('MATCH (n) DETACH DELETE n');
    $this->graph->run('CREATE CONSTRAINT person_id IF NOT EXISTS FOR (p:Person) REQUIRE p.id IS UNIQUE');
});

afterEach(function () {
    File::deleteDirectory($this->backupDirectory);
    Artisan::call('migrate:fresh', ['--force' => true]);
    $this->graph->run('MATCH (n) DETACH DELETE n');
    foreach ($this->graph->run('SHOW CONSTRAINTS YIELD name') as $row) {
        $this->graph->run('DROP CONSTRAINT '.$row->get('name'));
    }
});

/**
 * Seed both databases and return the timestamp of a backup taken from them.
 */
function seededBackup(): string
{
    User::factory()->count(3)->create();
    $graph = app(Neo4jConnection::class)->client();
    $graph->run("CREATE (:Person {id: 'a', name: 'Frodo', realm_id: 1})-[:KNOWS {confidence: 0.9}]->(:Person {id: 'b', name: 'Sam', realm_id: 1})");
    $graph->run("CREATE (:Place {name: 'The Shire'})");

    test()->artisan('ithildin:backup')->assertSuccessful();

    return preg_replace('/-postgres\.dump\.enc$/', '', collect(File::files(config('filesystems.disks.backups.root')))
        ->map->getFilename()->first(fn ($name) => str_ends_with($name, '-postgres.dump.enc')));
}

/**
 * Remove everything from both databases, including Neo4j constraints.
 */
function wipeBoth(): void
{
    Schema::dropAllTables();
    $graph = app(Neo4jConnection::class)->client();
    $graph->run('MATCH (n) DETACH DELETE n');
    foreach ($graph->run('SHOW CONSTRAINTS YIELD name') as $row) {
        $graph->run('DROP CONSTRAINT '.$row->get('name'));
    }
}

/**
 * Count users, nodes and relationships.
 *
 * @return array{users: int, nodes: int, relationships: int}
 */
function counts(): array
{
    $graph = app(Neo4jConnection::class)->client();

    return [
        'users' => DB::table('users')->count(),
        'nodes' => $graph->run('MATCH (n) RETURN count(n) AS c')->first()->get('c'),
        'relationships' => $graph->run('MATCH ()-[r]->() RETURN count(r) AS c')->first()->get('c'),
    ];
}

test('a backup restores into emptied databases with the same row and node counts', function () {
    $timestamp = seededBackup();
    $before = counts();
    expect($before)->toBe(['users' => 3, 'nodes' => 3, 'relationships' => 1]);

    wipeBoth();
    $this->artisan('ithildin:restore', ['timestamp' => $timestamp])->assertSuccessful();

    expect(counts())->toBe($before);
    $properties = $this->graph->run("MATCH (:Person {id: 'a'})-[r:KNOWS]->(p:Person) RETURN r.confidence AS c, p.name AS name")->first();
    expect($properties->get('c'))->toBe(0.9)->and($properties->get('name'))->toBe('Sam');
    expect(Schema::hasTable('users'))->toBeTrue();
});

test('the restore rejects a timestamp that is not in the backup format', function () {
    $this->artisan('ithildin:restore', ['timestamp' => '../20261204-030000'])->assertFailed();
});

test('the restore refuses a non-empty PostgreSQL database unless forced', function () {
    $timestamp = seededBackup();
    User::factory()->create();
    $this->graph->run('MATCH (n) DETACH DELETE n');

    $this->artisan('ithildin:restore', ['timestamp' => $timestamp])->assertFailed();
    expect(DB::table('users')->count())->toBe(4)->and(counts()['nodes'])->toBe(0);

    $this->artisan('ithildin:restore', ['timestamp' => $timestamp, '--force' => true])->assertSuccessful();
    expect(counts())->toBe(['users' => 3, 'nodes' => 3, 'relationships' => 1]);
});

test('the restore refuses a non-empty Neo4j database unless forced', function () {
    $timestamp = seededBackup();
    Schema::dropAllTables();
    $this->graph->run("CREATE (:Person {id: 'z', name: 'Gollum'})");

    $this->artisan('ithildin:restore', ['timestamp' => $timestamp])->assertFailed();
    expect(Schema::hasTable('users'))->toBeFalse()
        ->and($this->graph->run('MATCH (n) RETURN count(n) AS c')->first()->get('c'))->toBe(4);

    $this->artisan('ithildin:restore', ['timestamp' => $timestamp, '--force' => true])->assertSuccessful();
    expect(counts())->toBe(['users' => 3, 'nodes' => 3, 'relationships' => 1]);
});

test('the restore fails and changes nothing with another BACKUP_KEY', function () {
    $timestamp = seededBackup();
    wipeBoth();
    config()->set('ithildin.backups.key', 'base64:'.base64_encode(random_bytes(32)));

    $this->artisan('ithildin:restore', ['timestamp' => $timestamp])->assertFailed();

    expect(Schema::hasTable('users'))->toBeFalse()
        ->and($this->graph->run('MATCH (n) RETURN count(n) AS c')->first()->get('c'))->toBe(0);
});

test('the restore fails and changes nothing when one backup file is truncated', function () {
    $timestamp = seededBackup();
    wipeBoth();
    $file = $this->backupDirectory.'/'.$timestamp.'-neo4j.cypher.enc';
    file_put_contents($file, substr(file_get_contents($file), 0, 60));

    $this->artisan('ithildin:restore', ['timestamp' => $timestamp])->assertFailed();

    expect(Schema::hasTable('users'))->toBeFalse();
});

test('the restore fails for an unknown timestamp', function () {
    $this->artisan('ithildin:restore', ['timestamp' => '19990101-000000'])->assertFailed();
});

test('the restore refuses a Neo4j database without nodes but with a leftover constraint before touching PostgreSQL', function () {
    $timestamp = seededBackup();
    Schema::dropAllTables();
    $this->graph->run('MATCH (n) DETACH DELETE n');

    $this->artisan('ithildin:restore', ['timestamp' => $timestamp])->assertFailed();

    expect(Schema::hasTable('users'))->toBeFalse();

    $this->artisan('ithildin:restore', ['timestamp' => $timestamp, '--force' => true])->assertSuccessful();
    expect(counts())->toBe(['users' => 3, 'nodes' => 3, 'relationships' => 1]);
});

test('the restore refuses a Neo4j database without nodes but with a leftover index', function () {
    $timestamp = seededBackup();
    wipeBoth();
    $this->graph->run('CREATE INDEX person_name IF NOT EXISTS FOR (p:Person) ON (p.name)');

    try {
        $this->artisan('ithildin:restore', ['timestamp' => $timestamp])->assertFailed();
        expect(Schema::hasTable('users'))->toBeFalse();
    } finally {
        $this->graph->run('DROP INDEX person_name IF EXISTS');
    }
});
