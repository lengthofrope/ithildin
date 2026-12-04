<?php

use App\Backups\BackupStore;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->backupDirectory = sys_get_temp_dir().'/ithildin-backups-'.bin2hex(random_bytes(4));
    File::makeDirectory($this->backupDirectory);
    config()->set('filesystems.disks.backups', ['driver' => 'local', 'root' => $this->backupDirectory]);
    Storage::forgetDisk('backups');
});

afterEach(function () {
    File::deleteDirectory($this->backupDirectory);
});

test('the backup is scheduled nightly at 03:00', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn (Event $event) => str_contains($event->command, 'ithildin:backup'));

    expect($event)->not->toBeNull()->and($event->expression)->toBe('0 3 * * *');
});

test('backups older than the retention are removed and newer ones and other files are kept', function () {
    config()->set('ithildin.backups.retention_days', 14);
    Carbon::setTestNow('2026-12-20 03:00:00');
    $names = [
        '20261205-030000-postgres.dump.enc',
        '20261205-030000-neo4j.cypher.enc',
        '20261206-030000-postgres.dump.enc',
        '20261206-030000-neo4j.cypher.enc',
        '20261219-030000-postgres.dump.enc',
        'notes.txt',
    ];
    foreach ($names as $name) {
        touch($this->backupDirectory.'/'.$name);
    }

    app(BackupStore::class)->prune();

    expect(collect(File::files($this->backupDirectory))->map->getFilename()->sort()->values()->all())
        ->toBe(['20261206-030000-neo4j.cypher.enc', '20261206-030000-postgres.dump.enc', '20261219-030000-postgres.dump.enc', 'notes.txt']);
});

test('a successful backup prunes old backups', function () {
    config()->set('ithildin.backups.key', 'base64:'.base64_encode(random_bytes(32)));
    config()->set('ithildin.backups.retention_days', 14);
    touch($this->backupDirectory.'/20200101-030000-postgres.dump.enc');

    $this->artisan('ithildin:backup')->assertSuccessful();

    expect(File::exists($this->backupDirectory.'/20200101-030000-postgres.dump.enc'))->toBeFalse();
});
