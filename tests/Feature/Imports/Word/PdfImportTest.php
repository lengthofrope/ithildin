<?php

use App\Imports\ImportBatchStatus;
use App\Imports\ImportRowStatus;
use App\Imports\Word\ChunkPacker;
use App\Imports\Word\DocxSplitter;
use App\Imports\Word\WordImport;
use App\Imports\Word\WordImportUndo;
use App\Models\ImportBatch;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\EmbedNote;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/../../../Fixtures/word/docx-fixture.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    $this->user = User::factory()->create();
    $this->realm = Realm::factory()->create();
    app(MembershipManager::class)->add($this->user, $this->realm, RealmRole::RealmAdmin);
});

/**
 * An upload of one of the PDF fixtures under the given client name.
 */
function pdfUpload(string $fixture, string $name): UploadedFile
{
    return new UploadedFile(__DIR__.'/../../../Fixtures/imports/'.$fixture, $name, null, null, true);
}

/**
 * A small .docx upload.
 */
function smallDocx(): UploadedFile
{
    return new UploadedFile(docxFixture([['paragraph', 'Bob lives in Delft.']]), 'bob.docx', null, null, true);
}

it('imports a PDF and a DOCX in one upload into one batch with a row and a note per chunk in file order', function () {
    $result = app(WordImport::class)->import($this->user, $this->realm, [pdfUpload('two-pages.pdf', 'pages.pdf'), smallDocx()], NoteVisibility::Private);

    $batch = $result->batch;
    $rows = $batch->rows()->orderBy('row_number')->get();
    $notes = Note::query()->where('import_batch_id', $batch->id)->get();

    expect($batch->kind)->toBe('word')
        ->and($batch->original_name)->toBe('2 documents')
        ->and($result->rejected)->toBe([])
        ->and($rows->count())->toBeGreaterThanOrEqual(3)
        ->and($rows->pluck('data.file')->unique()->values()->all())->toBe(['pages.pdf', 'bob.docx'])
        ->and($rows->every(fn ($row) => $row->status === ImportRowStatus::Written && $row->note_id !== null))->toBeTrue()
        ->and($notes)->toHaveCount($rows->count())
        ->and($notes->every(fn (Note $note) => $note->visibility === NoteVisibility::Private))->toBeTrue();
    Queue::assertPushed(EmbedNote::class, $rows->count());
});

it('rejects an image-only PDF, an unreadable PDF and an oversized file by name while importing the others', function () {
    $broken = tempnam(sys_get_temp_dir(), 'bad');
    file_put_contents($broken, 'not a pdf');
    $huge = tempnam(sys_get_temp_dir(), 'big');
    file_put_contents($huge, str_repeat('a', 20 * 1024 * 1024 + 1));

    $result = app(WordImport::class)->import($this->user, $this->realm, [
        pdfUpload('image-only.pdf', 'scan.pdf'),
        new UploadedFile($broken, 'broken.pdf', null, null, true),
        new UploadedFile($huge, 'huge.pdf', null, null, true),
        smallDocx(),
    ], NoteVisibility::Shared);
    unlink($broken);
    unlink($huge);

    expect($result->created)->toBe(1)
        ->and($result->batch->original_name)->toBe('bob.docx')
        ->and($result->rejected)->toBe([
            ['file' => 'scan.pdf', 'reason' => 'The PDF holds no text; scanned PDFs are not supported.'],
            ['file' => 'broken.pdf', 'reason' => 'The file is not a readable PDF.'],
            ['file' => 'huge.pdf', 'reason' => 'The file may not be larger than 20 MB.'],
        ]);
});

it('creates no new notes when the same PDF is uploaded again', function () {
    $first = app(WordImport::class)->import($this->user, $this->realm, [pdfUpload('two-pages.pdf', 'pages.pdf')], NoteVisibility::Shared);

    $again = app(WordImport::class)->import($this->user, $this->realm, [pdfUpload('two-pages.pdf', 'renamed.pdf')], NoteVisibility::Shared);

    expect($again->created)->toBe(0)
        ->and($again->skipped)->toBe($first->created)
        ->and($again->batch)->toBeNull()
        ->and(Note::count())->toBe($first->created);
});

it('withdraws the notes of a PDF batch on undo like a Word batch', function () {
    $batch = app(WordImport::class)->import($this->user, $this->realm, [pdfUpload('two-pages.pdf', 'pages.pdf')], NoteVisibility::Shared)->batch;

    app(WordImportUndo::class)->undo($this->user, $batch);

    expect($batch->fresh()->status)->toBe(ImportBatchStatus::Undone)
        ->and(Note::query()->where('import_batch_id', $batch->id)->whereNull('withdrawn_at')->count())->toBe(0);
});

it('rejects the files not read yet by name once the upload time budget is spent and imports the ones read so far', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-06 10:00:00'));
    $slow = new class(new ChunkPacker(2000)) extends DocxSplitter {
        public function split(string $path): array
        {
            Carbon::setTestNow(Carbon::now()->addSeconds(241));

            return parent::split($path);
        }
    };
    app()->instance(DocxSplitter::class, $slow);

    $result = app(WordImport::class)->import($this->user, $this->realm, [smallDocx(), pdfUpload('two-pages.pdf', 'late.pdf')], NoteVisibility::Shared);
    Carbon::setTestNow();

    expect($result->created)->toBe(1)
        ->and($result->batch->original_name)->toBe('bob.docx')
        ->and($result->rejected)->toBe([['file' => 'late.pdf', 'reason' => 'Not read: the upload took too long. Import this file on its own.']]);
});
