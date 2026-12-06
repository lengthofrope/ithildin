<?php

use App\Imports\ImportBatchStatus;
use App\Imports\ImportRowStatus;
use App\Imports\Word\WordImport;
use App\Models\ImportBatch;
use App\Models\ImportRow;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\EmbedNote;
use App\Notes\NoteOrigin;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../../../Fixtures/word/docx-fixture.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    $this->user = User::factory()->create();
    $this->realm = Realm::factory()->create();
    app(MembershipManager::class)->add($this->user, $this->realm, RealmRole::Contributor);
});

/**
 * A .docx upload with three headed sections.
 */
function threeHeadingUpload(string $name = 'albums.docx'): UploadedFile
{
    return new UploadedFile(docxFixture([
        ['heading', 'Albums'], ['paragraph', 'Anna loves Kind of Blue.'],
        ['heading', 'Places'], ['paragraph', 'Anna lives in Utrecht.'],
        ['heading', 'Plans'], ['paragraph', 'A trip to Lisbon.'],
    ]), $name, null, null, true);
}

it('creates one word batch with a row and an import note per chunk', function () {
    $result = app(WordImport::class)->import($this->user, $this->realm, [threeHeadingUpload()], NoteVisibility::Private);

    $batch = $result->batch;
    $notes = Note::query()->where('import_batch_id', $batch->id)->orderBy('created_at')->orderBy('id')->get();

    expect($batch->kind)->toBe('word')
        ->and($batch->status)->toBe(ImportBatchStatus::Done)
        ->and($batch->realm_id)->toBe($this->realm->id)
        ->and($batch->rows)->toHaveCount(3)
        ->and($result->created)->toBe(3)
        ->and($notes)->toHaveCount(3)
        ->and($notes->every(fn (Note $note) => $note->origin === NoteOrigin::Import && $note->visibility === NoteVisibility::Private && $note->author_id === $this->user->id))->toBeTrue()
        ->and($notes->pluck('metadata.file')->unique()->all())->toBe(['albums.docx'])
        ->and($notes->pluck('metadata.position')->sort()->values()->all())->toBe([1, 2, 3])
        ->and($batch->rows->every(fn (ImportRow $row) => $row->status === ImportRowStatus::Written && $row->note_id !== null))->toBeTrue();
    Queue::assertPushed(EmbedNote::class, 3);
});

it('adds no notes when the same documents are imported again', function () {
    app(WordImport::class)->import($this->user, $this->realm, [threeHeadingUpload()], NoteVisibility::Shared);

    $again = app(WordImport::class)->import($this->user, $this->realm, [threeHeadingUpload('renamed.docx')], NoteVisibility::Shared);

    expect($again->created)->toBe(0)
        ->and($again->skipped)->toBe(3)
        ->and($again->batch)->toBeNull()
        ->and(Note::count())->toBe(3)
        ->and(ImportBatch::count())->toBe(1);
});

it('imports a repeated file within one upload only once', function () {
    $result = app(WordImport::class)->import($this->user, $this->realm, [threeHeadingUpload('a.docx'), threeHeadingUpload('b.docx')], NoteVisibility::Shared);

    expect($result->created)->toBe(3)
        ->and($result->skipped)->toBe(3)
        ->and($result->batch->rows->where('status', ImportRowStatus::Duplicate)->count())->toBe(3);
});

it('reports an invalid file by name and keeps importing the others', function () {
    $bad = tempnam(sys_get_temp_dir(), 'bad').'.docx';
    file_put_contents($bad, 'nope');

    $result = app(WordImport::class)->import($this->user, $this->realm, [new UploadedFile($bad, 'broken.docx', null, null, true), threeHeadingUpload()], NoteVisibility::Shared);

    expect($result->created)->toBe(3)
        ->and($result->rejected)->toBe([['file' => 'broken.docx', 'reason' => $result->rejected[0]['reason']]]);
});

it('rejects files that are not docx without creating a batch', function () {
    $txt = tempnam(sys_get_temp_dir(), 'txt');
    file_put_contents($txt, 'plain');

    $result = app(WordImport::class)->import($this->user, $this->realm, [new UploadedFile($txt, 'notes.txt', null, null, true)], NoteVisibility::Shared);

    expect($result->batch)->toBeNull()
        ->and($result->rejected)->toBe([['file' => 'notes.txt', 'reason' => 'Upload a .docx or .pdf file.']])
        ->and(ImportBatch::count())->toBe(0);
});

it('keeps every rejection of same-named uploads in upload order', function () {
    $first = tempnam(sys_get_temp_dir(), 'txt');
    $second = tempnam(sys_get_temp_dir(), 'bad');
    file_put_contents($first, 'plain');
    file_put_contents($second, 'nope');

    $result = app(WordImport::class)->import($this->user, $this->realm, [
        new UploadedFile($first, 'same.docx.txt', null, null, true),
        new UploadedFile($second, 'same.docx.txt', null, null, true),
    ], NoteVisibility::Shared);

    expect($result->rejected)->toHaveCount(2)
        ->and(array_column($result->rejected, 'file'))->toBe(['same.docx.txt', 'same.docx.txt']);
});

it('refuses users who may not write in the realm', function () {
    $viewer = User::factory()->create();
    app(MembershipManager::class)->add($viewer, $this->realm, RealmRole::ReaderAll);

    app(WordImport::class)->import($viewer, $this->realm, [threeHeadingUpload()], NoteVisibility::Shared);
})->throws(AuthorizationException::class);

it('leaves no batch and no notes behind when a note of the batch cannot be captured', function () {
    config(['ithildin.word_import.max_chars' => 30000]);
    $upload = new UploadedFile(docxFixture([
        ['paragraph', 'Anna lives in Utrecht.'],
        ['paragraph', str_repeat('a', 20001)],
    ]), 'long.docx', null, null, true);

    try {
        app(WordImport::class)->import($this->user, $this->realm, [$upload], NoteVisibility::Shared);
    } catch (ValidationException) {
    }

    expect(ImportBatch::count())->toBe(0)
        ->and(Note::count())->toBe(0);
});
