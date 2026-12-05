<?php

namespace App\Http\Controllers\Imports;

use App\Models\ImportBatch;
use App\Models\Realm;
use App\Notes\NoteVisibility;
use App\Realms\ActiveRealmResolver;
use Illuminate\Http\Request;

/**
 * Finds a batch of the active realm that the signed-in user may see: shared batches and their own private ones; anything else is not found.
 */
trait ResolvesImportBatch
{
    /**
     * The batch with the id, or a 404.
     */
    private function visibleBatch(Request $request, ActiveRealmResolver $resolver, int|string $id): ImportBatch
    {
        $user = $request->user();
        $realm = $resolver->resolve($user);
        $batch = $realm === null ? null : ImportBatch::query()
            ->where('realm_id', $realm->id)
            ->where(fn ($query) => $query->where('visibility', NoteVisibility::Shared->value)->orWhere('uploader_id', $user->id))
            ->find($id);

        abort_if($batch === null, 404);

        return $batch->setRelation('realm', $realm);
    }
}
