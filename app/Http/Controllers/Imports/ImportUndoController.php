<?php

namespace App\Http\Controllers\Imports;

use App\Http\Controllers\Controller;
use App\Imports\ImportBatchStatus;
use App\Imports\ImportReviewRefused;
use App\Imports\ImportUndo;
use App\Realms\ActiveRealmResolver;
use App\Realms\RealmAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Takes a done batch out of the graph again, after a confirmation page.
 */
class ImportUndoController extends Controller
{
    use ResolvesImportBatch;

    /**
     * @param ActiveRealmResolver $resolver resolves the realm the user is working in
     * @param RealmAccess $access the rule for who may manage which realm
     * @param ImportUndo $undo takes the batch out of the graph
     */
    public function __construct(
        private readonly ActiveRealmResolver $resolver,
        private readonly RealmAccess $access,
        private readonly ImportUndo $undo,
    ) {
    }

    /**
     * Ask for confirmation before the undo.
     *
     * @throws AuthorizationException when the user may not manage the batch's realm
     */
    public function confirm(Request $request, int $batch): View|RedirectResponse
    {
        $batch = $this->visibleBatch($request, $this->resolver, $batch);

        if (! $this->access->mayManageMembers($request->user(), $batch->realm)) {
            throw new AuthorizationException('Only realm admins and global admins may undo an import.');
        }

        if ($batch->status !== ImportBatchStatus::Done) {
            return redirect()->route('imports.show', $batch)->withErrors(['undo' => __('Only a done batch can be undone.')]);
        }

        return view('imports.confirm-undo', ['batch' => $batch]);
    }

    /**
     * Undo the batch.
     *
     * @throws AuthorizationException when the user may not manage the batch's realm
     */
    public function destroy(Request $request, int $batch): RedirectResponse
    {
        $batch = $this->visibleBatch($request, $this->resolver, $batch);

        try {
            $this->undo->undo($request->user(), $batch);
        } catch (ImportReviewRefused $refused) {
            return redirect()->route('imports.show', $batch)->withErrors(['undo' => $refused->getMessage()]);
        }

        return redirect()->route('imports.show', $batch)->with('status', __('Import undone.'));
    }
}
