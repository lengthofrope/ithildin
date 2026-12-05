<?php

namespace App\Imports;

use App\Models\ImportBatch;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\RealmAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Turns an uploaded file into an import batch with one row per data row of the picked sheet.
 */
class ImportBatches
{
    public const MAX_KILOBYTES = 20480;

    private const EXTENSIONS = ['csv', 'xlsx'];

    private const CHUNK = 500;

    /**
     * @param RealmAccess $access the rule for who may write in which realm
     * @param ImportFileReader $reader reads the uploaded file
     */
    public function __construct(
        private readonly RealmAccess $access,
        private readonly ImportFileReader $reader,
    ) {
    }

    /**
     * Store the file and create the batch in status uploaded with its rows; the file is removed again when the batch cannot be saved.
     *
     * @throws AuthorizationException when the user may not write in the realm
     * @throws ValidationException when the file is unsupported, too big, unreadable, empty or lacks the sheet
     */
    public function upload(User $user, Realm $realm, UploadedFile $file, NoteVisibility $visibility, ?string $sheet = null): ImportBatch
    {
        if (! $this->access->mayWrite($user, $realm)) {
            throw new AuthorizationException('You may not import into this realm.');
        }

        $this->assertAcceptable($file);
        $rows = $this->readRows($file, $sheet);

        $storedPath = $file->store('imports', 'local');

        try {
            return DB::transaction(function () use ($user, $realm, $file, $visibility, $sheet, $rows, $storedPath): ImportBatch {
                $batch = ImportBatch::create([
                    'realm_id' => $realm->id,
                    'uploader_id' => $user->id,
                    'original_name' => $file->getClientOriginalName(),
                    'stored_path' => $storedPath,
                    'sheet' => $sheet,
                    'visibility' => $visibility,
                    'status' => ImportBatchStatus::Uploaded,
                    'total_rows' => count($rows),
                ]);

                foreach (array_chunk($rows, self::CHUNK, true) as $chunk) {
                    $batch->rows()->insert($this->rowRecords($batch, $chunk));
                }

                return $batch;
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($storedPath);

            throw $exception;
        }
    }

    /**
     * Refuse files with an unsupported extension or over the size limit.
     *
     * @throws ValidationException
     */
    private function assertAcceptable(UploadedFile $file): void
    {
        $extension = strtolower($file->getClientOriginalExtension());

        if (! in_array($extension, self::EXTENSIONS, true)) {
            throw ValidationException::withMessages(['file' => 'Upload a CSV or XLSX file.']);
        }

        if ($file->getSize() > self::MAX_KILOBYTES * 1024) {
            throw ValidationException::withMessages(['file' => 'The file may not be larger than 20 MB.']);
        }
    }

    /**
     * Read the data rows of the picked sheet, keyed by row number.
     *
     * @return array<int, array<string, string>>
     *
     * @throws ValidationException
     */
    private function readRows(UploadedFile $file, ?string $sheet): array
    {
        $path = $file->getRealPath();

        try {
            if ($sheet !== null && ! in_array($sheet, $this->reader->sheetNames($path), true)) {
                throw ValidationException::withMessages(['sheet' => "The file has no sheet named {$sheet}."]);
            }

            $rows = iterator_to_array($this->reader->rows($path, $sheet));
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw ValidationException::withMessages(['file' => 'The file could not be read.']);
        }

        if ($rows === []) {
            throw ValidationException::withMessages(['file' => 'The file has no data rows.']);
        }

        return $rows;
    }

    /**
     * Build the insert records of one chunk of rows.
     *
     * @param array<int, array<string, string>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function rowRecords(ImportBatch $batch, array $rows): array
    {
        $now = now();
        $records = [];

        foreach ($rows as $number => $data) {
            $records[] = [
                'realm_id' => $batch->realm_id,
                'import_batch_id' => $batch->id,
                'row_number' => $number,
                'row_hash' => hash('sha256', json_encode(array_values($data), JSON_THROW_ON_ERROR)),
                'data' => json_encode($data, JSON_THROW_ON_ERROR),
                'status' => ImportRowStatus::Pending->value,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        return $records;
    }
}
