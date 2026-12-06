<?php

namespace App\Http\Controllers\Imports;

use App\Extraction\ExtractionMetrics;
use App\Http\Controllers\Controller;
use App\Imports\ImportBatchStatus;
use App\Imports\ImportReviewRefused;
use App\Imports\Word\WordImport;
use App\Imports\Word\WordImportUndo;
use App\Models\ImportBatch;
use App\Notes\NoteVisibility;
use App\Realms\ActiveRealmResolver;
use App\Realms\RealmAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The document import pages (Word and PDF): the upload form with the document batches of the active realm, one batch with its notes, and the undo.
 */
class WordImportController extends Controller
{
    use ResolvesImportBatch;

    /**
     * @param ActiveRealmResolver $resolver resolves the realm the user is working in
     * @param RealmAccess $access the rule for who may write in and manage which realm
     * @param WordImport $import turns the uploads into a batch of notes
     * @param WordImportUndo $undo takes a batch out of the realm again
     * @param ExtractionMetrics $metrics the figures over the reviewed notes of a batch
     */
    public function __construct(
        private readonly ActiveRealmResolver $resolver,
        private readonly RealmAccess $access,
        private readonly WordImport $import,
        private readonly WordImportUndo $undo,
        private readonly ExtractionMetrics $metrics,
    ) {
    }

    /**
     * Show the document batches the user may see and, for writers, the upload form.
     */
    public function index(Request $request): View
    {
        $user = $request->user();
        $realm = $this->resolver->resolve($user);

        return view('imports.word.index', [
            'realm' => $realm,
            'mayWrite' => $realm !== null && $this->access->mayWrite($user, $realm),
            'batches' => $realm === null ? collect() : ImportBatch::query()
                ->where('realm_id', $realm->id)
                ->where('kind', WordImport::KIND)
                ->where(fn ($query) => $query->where('visibility', NoteVisibility::Shared->value)->orWhere('uploader_id', $user->id))
                ->latest('id')
                ->get(),
            'rejected' => $request->session()->get('word_rejected', []),
        ]);
    }

    /**
     * Import the uploaded documents; unreadable files are reported by name.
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

        $data = $request->validate([
            'files' => ['required', 'array', 'min:1'],
            'files.*' => ['file'],
            'visibility' => ['required', Rule::enum(NoteVisibility::class)],
        ]);

        $result = $this->import->import($user, $realm, $data['files'], NoteVisibility::from($data['visibility']));

        if ($result->batch === null) {
            return redirect()->route('imports.word.index')
                ->with('word_rejected', $result->rejected)
                ->with('status', $result->rejected === [] ? __('Nothing new to import.') : __('No document could be imported.'));
        }

        return redirect()->route('imports.word.show', $result->batch)
            ->with('word_rejected', $result->rejected)
            ->with('status', __(':created notes created, :skipped skipped as already imported.', ['created' => $result->created, 'skipped' => $result->skipped]));
    }

    /**
     * Show the batch with its rows and the notes created from them.
     */
    public function show(Request $request, int $batch): View
    {
        $batch = $this->wordBatch($request, $batch);

        return view('imports.word.show', [
            'batch' => $batch,
            'metrics' => $this->metrics->forBatch($request->user(), $batch),
            'rows' => $batch->rows()->orderBy('row_number')->get(),
            'mayManage' => $this->access->mayManageMembers($request->user(), $batch->realm),
            'rejected' => $request->session()->get('word_rejected', []),
        ]);
    }

    /**
     * Ask for confirmation before the undo.
     *
     * @throws AuthorizationException when the user may not manage the batch's realm
     */
    public function confirmUndo(Request $request, int $batch): View|RedirectResponse
    {
        $batch = $this->wordBatch($request, $batch);

        if (! $this->access->mayManageMembers($request->user(), $batch->realm)) {
            throw new AuthorizationException('Only realm admins and global admins may undo an import.');
        }

        if ($batch->status !== ImportBatchStatus::Done) {
            return redirect()->route('imports.word.show', $batch)->withErrors(['undo' => __('Only a done batch can be undone.')]);
        }

        return view('imports.word.confirm-undo', ['batch' => $batch]);
    }

    /**
     * Undo the batch.
     *
     * @throws AuthorizationException when the user may not manage the batch's realm
     */
    public function destroy(Request $request, int $batch): RedirectResponse
    {
        $batch = $this->wordBatch($request, $batch);

        try {
            $this->undo->undo($request->user(), $batch);
        } catch (ImportReviewRefused $refused) {
            return redirect()->route('imports.word.show', $batch)->withErrors(['undo' => $refused->getMessage()]);
        }

        return redirect()->route('imports.word.show', $batch)->with('status', __('Import undone.'));
    }

    /**
     * The visible batch of the active realm, or a 404 when it is not a Word batch.
     */
    private function wordBatch(Request $request, int $id): ImportBatch
    {
        return $this->visibleBatch($request, $this->resolver, $id, WordImport::KIND);
    }
}
