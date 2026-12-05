<?php

namespace App\Http\Controllers\Imports;

use App\Http\Controllers\Controller;
use App\Realms\ActiveRealmResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Reports how far a batch has come, for the page that polls it.
 */
class ImportProgressController extends Controller
{
    use ResolvesImportBatch;

    /**
     * @param ActiveRealmResolver $resolver resolves the realm the user is working in
     */
    public function __construct(private readonly ActiveRealmResolver $resolver)
    {
    }

    /**
     * The status and the processed and total rows and the proposal run of the batch.
     */
    public function show(Request $request, int $batch): JsonResponse
    {
        $batch = $this->visibleBatch($request, $this->resolver, $batch);

        return response()->json([
            'status' => $batch->status->value,
            'processed_rows' => $batch->processed_rows,
            'total_rows' => $batch->total_rows,
            'proposal_run' => $batch->proposal_run,
        ]);
    }
}
