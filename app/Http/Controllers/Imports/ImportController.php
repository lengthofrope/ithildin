<?php

namespace App\Http\Controllers\Imports;

use App\Http\Controllers\Controller;
use App\Imports\ImportBatches;
use App\Imports\ImportFileReader;
use App\Imports\Suggestion\MappingSuggestions;
use App\Models\ImportBatch;
use App\Models\Realm;
use App\Notes\NoteVisibility;
use App\Realms\ActiveRealmResolver;
use App\Realms\RealmAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

/**
 * Lists the import batches of the active realm and turns an upload into a batch, asking for the sheet of a workbook with several.
 */
class ImportController extends Controller
{
    private const PENDING_KEY = 'imports.pending';

    /**
     * @param ActiveRealmResolver $resolver resolves the realm the user is working in
     * @param RealmAccess $access the rule for who may write in which realm
     * @param ImportBatches $batches turns an upload into a batch
     * @param ImportFileReader $reader reads the sheet names of an upload
     * @param MappingSuggestions $suggestions recognises a preset or queues a mapping suggestion for a new batch
     */
    public function __construct(
        private readonly ActiveRealmResolver $resolver,
        private readonly RealmAccess $access,
        private readonly ImportBatches $batches,
        private readonly ImportFileReader $reader,
        private readonly MappingSuggestions $suggestions,
    ) {
    }

    /**
     * Show the batches the user may see and, for writers, the upload form or the sheet question.
     */
    public function index(Request $request): View
    {
        $user = $request->user();
        $realm = $this->resolver->resolve($user);

        return view('imports.index', [
            'realm' => $realm,
            'mayWrite' => $realm !== null && $this->access->mayWrite($user, $realm),
            'pending' => $realm === null ? null : $this->pendingFor($request, $realm),
            'batches' => $realm === null ? collect() : ImportBatch::query()
                ->where('realm_id', $realm->id)
                ->where('kind', 'structured')
                ->where(fn ($query) => $query->where('visibility', NoteVisibility::Shared->value)->orWhere('uploader_id', $user->id))
                ->with('preset')
                ->latest('id')
                ->get(),
        ]);
    }

    /**
     * Create the batch from the upload, or from the file waiting for its sheet.
     *
     * @throws AuthorizationException when the user may not write in the active realm
     */
    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $realm = $this->resolver->resolve($user);

        if ($realm === null || ! $this->access->mayWrite($user, $realm)) {
            throw new AuthorizationException('You may not import into this realm.');
        }

        $pending = $this->pendingFor($request, $realm);

        if ($request->has('sheet') && $pending !== null) {
            return $this->finishPending($request, $realm, $pending);
        }

        $data = $request->validate([
            'file' => ['required', 'file'],
            'visibility' => ['required', Rule::enum(NoteVisibility::class)],
        ]);
        $visibility = NoteVisibility::from($data['visibility']);
        $file = $request->file('file');
        $sheets = $this->sheetsOf($file);

        if (count($sheets) > 1) {
            return $this->askForSheet($request, $realm, $file, $visibility, $sheets);
        }

        $batch = $this->batches->upload($user, $realm, $file, $visibility, $sheets[0] ?? null);
        $this->forgetPending($request);
        $this->suggestions->begin($batch);

        return redirect()->route('imports.show', $batch)->with('status', __('File uploaded.'));
    }

    /**
     * The sheet names of a workbook; empty for anything else, which the upload then refuses.
     *
     * @return list<string>
     */
    private function sheetsOf(UploadedFile $file): array
    {
        if (strtolower($file->getClientOriginalExtension()) !== 'xlsx') {
            return [];
        }

        try {
            return $this->reader->sheetNames($file->getRealPath());
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Keep the file in the session and show the sheet question.
     *
     * @param list<string> $sheets
     */
    private function askForSheet(Request $request, Realm $realm, UploadedFile $file, NoteVisibility $visibility, array $sheets): RedirectResponse
    {
        $path = $file->storeAs('imports/pending', Str::uuid().'.xlsx', 'local');
        $this->forgetPending($request);
        $request->session()->put(self::PENDING_KEY, [
            'realm_id' => $realm->id,
            'path' => $path,
            'name' => $file->getClientOriginalName(),
            'visibility' => $visibility->value,
            'sheets' => $sheets,
        ]);

        return redirect()->route('imports.index');
    }

    /**
     * Create the batch from the waiting file and the picked sheet.
     *
     * @param array{realm_id: int, path: string, name: string, visibility: string, sheets: list<string>} $pending
     */
    private function finishPending(Request $request, Realm $realm, array $pending): RedirectResponse
    {
        $data = $request->validate(['sheet' => ['required', Rule::in($pending['sheets'])]]);
        $file = new UploadedFile(Storage::disk('local')->path($pending['path']), $pending['name'], null, null, true);

        $batch = $this->batches->upload($request->user(), $realm, $file, NoteVisibility::from($pending['visibility']), $data['sheet']);
        $this->forgetPending($request);
        $this->suggestions->begin($batch);

        return redirect()->route('imports.show', $batch)->with('status', __('File uploaded.'));
    }

    /**
     * The file waiting for its sheet when it was uploaded into this realm and is still stored; anything else is dropped.
     *
     * @return array{realm_id: int, path: string, name: string, visibility: string, sheets: list<string>}|null
     */
    private function pendingFor(Request $request, Realm $realm): ?array
    {
        $pending = $request->session()->get(self::PENDING_KEY);

        if ($pending === null) {
            return null;
        }

        if (($pending['realm_id'] ?? null) !== $realm->id || ! Storage::disk('local')->exists($pending['path'])) {
            $this->forgetPending($request);

            return null;
        }

        return $pending;
    }

    /**
     * Drop the file that waits for its sheet.
     */
    private function forgetPending(Request $request): void
    {
        $pending = $request->session()->pull(self::PENDING_KEY);

        if ($pending !== null) {
            Storage::disk('local')->delete($pending['path']);
        }
    }
}
