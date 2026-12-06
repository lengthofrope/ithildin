<?php

namespace App\Http\Controllers\Imports;

use App\Http\Controllers\Controller;
use App\Imports\ImportBatchStatus;
use App\Imports\Suggestion\MappingSuggestions;
use App\Realms\ActiveRealmResolver;
use App\Realms\RealmAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Lets a writer ask for a new mapping suggestion of a batch that still waits for its mapping.
 */
class MappingSuggestionController extends Controller
{
    use ResolvesImportBatch;

    private const REPEATABLE = [ImportBatchStatus::Uploaded, ImportBatchStatus::Review, ImportBatchStatus::Failed];

    /**
     * @param ActiveRealmResolver $resolver resolves the realm the user is working in
     * @param RealmAccess $access the rule for who may write in which realm
     * @param MappingSuggestions $suggestions starts the suggestion
     */
    public function __construct(
        private readonly ActiveRealmResolver $resolver,
        private readonly RealmAccess $access,
        private readonly MappingSuggestions $suggestions,
    ) {
    }

    /**
     * Queue a new suggestion; readers, other realms and batches that are proposing, writing, done or undone are not found.
     */
    public function store(Request $request, int $batch): RedirectResponse
    {
        $batch = $this->visibleBatch($request, $this->resolver, $batch);

        abort_unless($this->access->mayWrite($request->user(), $batch->realm) && in_array($batch->status, self::REPEATABLE, true), 404);

        $this->suggestions->queue($batch);

        return redirect()->route('imports.show', $batch)->with('status', __('Suggestion queued.'));
    }
}
