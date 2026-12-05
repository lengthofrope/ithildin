<?php

use App\Imports\ImportBatches;
use App\Imports\ImportBatchStatus;
use App\Imports\ImportRowStatus;
use App\Models\ImportBatch;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    $this->realm = Realm::factory()->create();
    $this->user = User::factory()->create();
    app(MembershipManager::class)->add($this->user, $this->realm, RealmRole::Contributor);
});

/**
 * Wrap contents or a fixture in an uploaded file with the given client name.
 */
function uploadOf(string $name, string $contents): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'upload');
    file_put_contents($path, $contents);

    return new UploadedFile($path, $name, null, null, true);
}

/**
 * Wrap a fixture file in an uploaded file.
 */
function fixtureUpload(string $fixture): UploadedFile
{
    return uploadOf($fixture, file_get_contents(base_path('tests/Fixtures/imports/'.$fixture)));
}

it('creates a batch in status uploaded with a row and a hash per data row', function () {
    $batch = app(ImportBatches::class)->upload($this->user, $this->realm, fixtureUpload('discogs-collection.csv'), NoteVisibility::Shared);

    expect($batch->status)->toBe(ImportBatchStatus::Uploaded)
        ->and($batch->realm_id)->toBe($this->realm->id)
        ->and($batch->uploader_id)->toBe($this->user->id)
        ->and($batch->original_name)->toBe('discogs-collection.csv')
        ->and($batch->total_rows)->toBe(40)
        ->and($batch->rows()->count())->toBe(40)
        ->and($batch->rows()->first()->status)->toBe(ImportRowStatus::Pending)
        ->and($batch->rows()->first()->row_hash)->toHaveLength(64)
        ->and($batch->rows()->first()->data['Artist'])->toBe('Aurora Vale');
    Storage::disk('local')->assertExists($batch->stored_path);
});

it('gives equal rows equal hashes and different rows different hashes', function () {
    $batch = app(ImportBatches::class)->upload($this->user, $this->realm, uploadOf('a.csv', "Artist,Title\nNova,One\nNova,One\nNova,Two\n"), NoteVisibility::Shared);
    $hashes = $batch->rows()->orderBy('row_number')->pluck('row_hash')->all();

    expect($hashes[0])->toBe($hashes[1])->and($hashes[0])->not->toBe($hashes[2]);
});

it('stores only the rows of the picked sheet', function () {
    $batch = app(ImportBatches::class)->upload($this->user, $this->realm, fixtureUpload('two-sheets.xlsx'), NoteVisibility::Private, 'Wishlist');

    expect($batch->sheet)->toBe('Wishlist')
        ->and($batch->visibility)->toBe(NoteVisibility::Private)
        ->and($batch->rows()->count())->toBe(3)
        ->and($batch->rows()->orderBy('row_number')->first()->data)->toBe(['Artist' => 'Nova', 'Title' => 'Night Signals']);
});

it('imports the first sheet when none is picked', function () {
    $batch = app(ImportBatches::class)->upload($this->user, $this->realm, fixtureUpload('two-sheets.xlsx'), NoteVisibility::Shared);

    expect($batch->rows()->count())->toBe(2);
});

it('refuses a sheet the file does not have', function () {
    app(ImportBatches::class)->upload($this->user, $this->realm, fixtureUpload('two-sheets.xlsx'), NoteVisibility::Shared, 'Nope');
})->throws(ValidationException::class);

it('refuses users who may not write in the realm', function () {
    $reader = User::factory()->create();
    app(MembershipManager::class)->add($reader, $this->realm, RealmRole::ReaderAll);

    app(ImportBatches::class)->upload($reader, $this->realm, fixtureUpload('discogs-collection.csv'), NoteVisibility::Shared);
})->throws(AuthorizationException::class);

it('refuses bad files and creates no batch', function (string $name, string $contents) {
    expect(fn () => app(ImportBatches::class)->upload($this->user, $this->realm, uploadOf($name, $contents), NoteVisibility::Shared))
        ->toThrow(ValidationException::class)
        ->and(ImportBatch::count())->toBe(0);
})->with([
    'empty file' => ['empty.csv', ''],
    'only headers' => ['headers.csv', "Artist,Title\n"],
    'unsupported extension' => ['notes.txt', "Artist,Title\nNova,One\n"],
    'old excel format' => ['old.xls', "Artist,Title\nNova,One\n"],
    'not a spreadsheet' => ['broken.xlsx', 'this is not a zip'],
]);

it('refuses files over 20 MB', function () {
    $file = UploadedFile::fake()->create('big.csv', 20 * 1024 + 1);

    expect(fn () => app(ImportBatches::class)->upload($this->user, $this->realm, $file, NoteVisibility::Shared))
        ->toThrow(ValidationException::class)
        ->and(ImportBatch::count())->toBe(0);
});

it('removes the stored file when the batch cannot be saved', function () {
    ImportBatch::created(fn () => throw new RuntimeException('Database gone'));

    try {
        expect(fn () => app(ImportBatches::class)->upload($this->user, $this->realm, fixtureUpload('discogs-collection.csv'), NoteVisibility::Shared))
            ->toThrow(RuntimeException::class, 'Database gone');
    } finally {
        ImportBatch::flushEventListeners();
    }

    expect(Storage::disk('local')->allFiles('imports'))->toBe([]);
});
