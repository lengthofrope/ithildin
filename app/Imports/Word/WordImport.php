<?php

namespace App\Imports\Word;

use App\Imports\ImportBatches;
use App\Imports\ImportBatchStatus;
use App\Imports\ImportRowStatus;
use App\Models\ImportBatch;
use App\Models\ImportRow;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteCapture;
use App\Notes\NoteOrigin;
use App\Notes\NoteVisibility;
use App\Realms\RealmAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Turns uploaded Word and PDF documents into notes in one reviewable, idempotent and undoable batch, one note per chunk.
 */
class WordImport
{
    public const KIND = 'word';

    /**
     * Seconds an upload may spend reading files; a PDF started just before it ends may take 60 more, which still fits in PHP's 300-second request limit.
     */
    public const READ_BUDGET_SECONDS = 220;

    /**
     * @param RealmAccess $access the rule for who may write in which realm
     * @param DocxSplitter $docx splits a Word document into chunks
     * @param PdfSplitter $pdf splits a PDF into chunks
     * @param NoteCapture $capture the single write path for notes
     */
    public function __construct(
        private readonly RealmAccess $access,
        private readonly DocxSplitter $docx,
        private readonly PdfSplitter $pdf,
        private readonly NoteCapture $capture,
    ) {
    }

    /**
     * Split every file, skip chunks that an earlier batch of the realm already imported and create one batch with a row per chunk and a note per new one; unreadable files are reported by name; the batch, its rows and its notes are created in one transaction, so a failing note leaves nothing behind.
     *
     * @param list<UploadedFile> $files
     *
     * @throws AuthorizationException when the user may not write in the realm
     */
    public function import(User $user, Realm $realm, array $files, NoteVisibility $visibility): WordImportResult
    {
        if (! $this->access->mayWrite($user, $realm)) {
            throw new AuthorizationException('You may not import into this realm.');
        }

        $rejected = [];
        $chunks = $this->readFiles($files, $rejected);
        $known = $this->knownHashes($user, $realm, array_column($chunks, 'hash'));
        $seen = [];

        foreach ($chunks as $index => $chunk) {
            $chunks[$index]['duplicate'] = isset($known[$chunk['hash']]) || isset($seen[$chunk['hash']]);
            $seen[$chunk['hash']] = true;
        }

        $created = count(array_filter($chunks, fn (array $chunk): bool => ! $chunk['duplicate']));
        $skipped = count($chunks) - $created;

        if ($created === 0) {
            return new WordImportResult(null, 0, $skipped, $rejected);
        }

        $names = array_values(array_unique(array_column($chunks, 'file')));

        $batch = DB::transaction(function () use ($user, $realm, $visibility, $names, $created, $skipped, $chunks): ImportBatch {
            $batch = $this->createBatch($user, $realm, $visibility, $names, $created, $skipped);

            foreach ($chunks as $number => $chunk) {
                $this->writeRow($user, $realm, $batch, $visibility, $number + 1, $chunk);
            }

            return $batch;
        });

        return new WordImportResult($batch->load('rows'), $created, $skipped, $rejected);
    }

    /**
     * Split the acceptable files into chunks with their hash and metadata; the others, and every file left once the total reading budget is spent, land in the rejected list.
     *
     * @param list<UploadedFile> $files
     * @param list<array{file: string, reason: string}> $rejected
     *
     * @return list<array{hash: string, file: string, chunk: DocumentChunk, duplicate?: bool}>
     */
    private function readFiles(array $files, array &$rejected): array
    {
        $chunks = [];
        $deadline = Carbon::now()->addSeconds(self::READ_BUDGET_SECONDS);

        foreach ($files as $file) {
            $name = $file->getClientOriginalName();

            if (Carbon::now()->greaterThanOrEqualTo($deadline)) {
                $rejected[] = ['file' => $name, 'reason' => 'Not read: the upload took too long. Import this file on its own.'];

                continue;
            }

            $extension = strtolower($file->getClientOriginalExtension());

            if (! in_array($extension, ['docx', 'pdf'], true)) {
                $rejected[] = ['file' => $name, 'reason' => 'Upload a .docx or .pdf file.'];

                continue;
            }

            if ($file->getSize() > ImportBatches::MAX_KILOBYTES * 1024) {
                $rejected[] = ['file' => $name, 'reason' => 'The file may not be larger than 20 MB.'];

                continue;
            }

            try {
                $parts = ($extension === 'pdf' ? $this->pdf : $this->docx)->split($file->getRealPath());
            } catch (InvalidDocumentFile $invalid) {
                $rejected[] = ['file' => $name, 'reason' => $invalid->getMessage()];

                continue;
            }

            $contentHash = hash_file('sha256', $file->getRealPath());

            foreach ($parts as $part) {
                $chunks[] = ['hash' => hash('sha256', $contentHash.':'.$part->position), 'file' => $name, 'chunk' => $part];
            }
        }

        return $chunks;
    }

    /**
     * The row hashes among the given ones that a done word batch of the realm already holds and that the user may see.
     *
     * @param list<string> $hashes
     *
     * @return array<string, true>
     */
    private function knownHashes(User $user, Realm $realm, array $hashes): array
    {
        return ImportRow::query()
            ->where('realm_id', $realm->id)
            ->whereIn('row_hash', $hashes)
            ->where('status', ImportRowStatus::Written->value)
            ->whereHas('batch', fn ($query) => $query
                ->where('kind', self::KIND)
                ->where('status', ImportBatchStatus::Done->value)
                ->where(fn ($visible) => $visible->where('visibility', NoteVisibility::Shared->value)->orWhere('uploader_id', $user->id)))
            ->pluck('row_hash')
            ->flip()
            ->map(fn (): bool => true)
            ->all();
    }

    /**
     * Create the finished batch that holds the rows, named after the files that gave chunks.
     *
     * @param list<string> $names
     */
    private function createBatch(User $user, Realm $realm, NoteVisibility $visibility, array $names, int $created, int $skipped): ImportBatch
    {
        return ImportBatch::create([
            'realm_id' => $realm->id,
            'kind' => self::KIND,
            'uploader_id' => $user->id,
            'original_name' => count($names) === 1 ? $names[0] : count($names).' documents',
            'stored_path' => '',
            'visibility' => $visibility,
            'status' => ImportBatchStatus::Done,
            'counts' => ['notes' => $created, 'skipped' => $skipped],
            'total_rows' => $created + $skipped,
            'processed_rows' => $created + $skipped,
        ]);
    }

    /**
     * Create the row of a chunk and, unless it is a duplicate, its import note.
     *
     * @param array{hash: string, file: string, chunk: DocumentChunk, duplicate?: bool} $chunk
     */
    private function writeRow(User $user, Realm $realm, ImportBatch $batch, NoteVisibility $visibility, int $number, array $chunk): void
    {
        $part = $chunk['chunk'];
        $metadata = ['file' => $chunk['file'], 'position' => $part->position, 'heading' => $part->heading];
        $noteId = null;

        if (! ($chunk['duplicate'] ?? false)) {
            $noteId = $this->capture->capture($user, $realm, $part->text, $visibility, null, NoteOrigin::Import, $batch->id, $metadata)->note->id;
        }

        $batch->rows()->create([
            'realm_id' => $realm->id,
            'row_number' => $number,
            'row_hash' => $chunk['hash'],
            'data' => $metadata,
            'status' => $noteId === null ? ImportRowStatus::Duplicate : ImportRowStatus::Written,
            'note_id' => $noteId,
        ]);
    }
}
