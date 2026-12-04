<?php

use App\Backups\BackupCipher;
use App\Graph\Neo4jConnection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->backupDirectory = sys_get_temp_dir().'/ithildin-backups-'.bin2hex(random_bytes(4));
    $this->backupKey = 'base64:'.base64_encode(random_bytes(32));
    File::makeDirectory($this->backupDirectory);
    config()->set('filesystems.disks.backups', ['driver' => 'local', 'root' => $this->backupDirectory]);
    config()->set('ithildin.backups.key', $this->backupKey);
    Storage::forgetDisk('backups');
    app(Neo4jConnection::class)->client()->run('MATCH (n) DETACH DELETE n');
});

afterEach(function () {
    File::deleteDirectory($this->backupDirectory);
});

/**
 * Decrypt a stored backup file and return its plaintext.
 */
function decryptedBackup(string $file, string $key): string
{
    $out = fopen('php://temp', 'w+b');
    (new BackupCipher($key))->decrypt(fopen($file, 'rb'), $out);
    rewind($out);

    return stream_get_contents($out);
}

test('the backup command writes an encrypted PostgreSQL and Neo4j dump', function () {
    app(Neo4jConnection::class)->client()->run("CREATE (:Person {name: 'Frodo'})");

    $this->artisan('ithildin:backup')->assertSuccessful();

    $files = collect(File::files($this->backupDirectory))->map->getFilename();
    expect($files)->toHaveCount(2);
    $postgres = $files->first(fn ($name) => preg_match('/^\d{8}-\d{6}-postgres\.dump\.enc$/', $name));
    $neo4j = $files->first(fn ($name) => preg_match('/^\d{8}-\d{6}-neo4j\.cypher\.enc$/', $name));
    expect($postgres)->not->toBeNull()->and($neo4j)->not->toBeNull();

    expect(decryptedBackup($this->backupDirectory.'/'.$postgres, $this->backupKey))->toStartWith('PGDMP');
    expect(decryptedBackup($this->backupDirectory.'/'.$neo4j, $this->backupKey))->toContain('Frodo');
    expect(file_get_contents($this->backupDirectory.'/'.$neo4j))->not->toContain('Frodo');
});

test('the backup command fails and leaves no file when Neo4j is unreachable', function () {
    config()->set('ithildin.neo4j.uri', 'bolt://neo4j-test:1');
    app()->forgetInstance(Neo4jConnection::class);

    $this->artisan('ithildin:backup')->assertFailed();

    expect(File::files($this->backupDirectory))->toBeEmpty();
});

test('the backup command fails and leaves no file when PostgreSQL cannot be dumped', function () {
    config()->set('database.connections.pgsql.port', 1);

    $this->artisan('ithildin:backup')->assertFailed();

    expect(File::files($this->backupDirectory))->toBeEmpty();
});

test('the backup command fails without a valid BACKUP_KEY', function () {
    config()->set('ithildin.backups.key', '');

    $this->artisan('ithildin:backup')->assertFailed();

    expect(File::files($this->backupDirectory))->toBeEmpty();
});

test('the backup command fails and keeps an existing backup with the same timestamp', function () {
    Carbon::setTestNow('2026-12-04 03:00:00');
    $existing = $this->backupDirectory.'/20261204-030000-postgres.dump.enc';
    file_put_contents($existing, 'earlier backup');

    $this->artisan('ithildin:backup')->assertFailed();

    expect(file_get_contents($existing))->toBe('earlier backup')
        ->and(collect(File::files($this->backupDirectory))->map->getFilename()->all())->toBe(['20261204-030000-postgres.dump.enc']);
});
