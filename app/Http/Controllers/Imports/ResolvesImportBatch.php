<?php

namespace App\Http\Controllers\Imports;

use App\Models\ImportBatch;
use App\Notes\NoteVisibility;
use App\Realms\ActiveRealmResolver;
use App\Realms\RealmAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

/**
 * Finds a batch of the given kind in the active realm that the signed-in user may see: shared batches and their own private ones; anything else is not found.
 */
trait ResolvesImportBatch
{
    /**
     * The batch of the kind with the id, or a 404; a batch of another kind is not found, so no screen acts on a batch it was not built for.
     */
    private function visibleBatch(Request $request, ActiveRealmResolver $resolver, int|string $id, string $kind = 'structured'): ImportBatch
    {
        $user = $request->user();
        $realm = $resolver->resolve($user);
        $batch = $realm === null ? null : ImportBatch::query()
            ->where('realm_id', $realm->id)
            ->where('kind', $kind)
            ->where(fn ($query) => $query->where('visibility', NoteVisibility::Shared->value)->orWhere('uploader_id', $user->id))
            ->find($id);

        abort_if($batch === null, 404);

        return $batch->setRelation('realm', $realm);
    }

    /**
     * The visible batch, refused unless the user may write in its realm.
     *
     * @throws AuthorizationException
     */
    private function writableBatch(Request $request, ActiveRealmResolver $resolver, RealmAccess $access, int|string $id): ImportBatch
    {
        $batch = $this->visibleBatch($request, $resolver, $id);

        if (! $access->mayWrite($request->user(), $batch->realm)) {
            throw new AuthorizationException('You may not change imports in this realm.');
        }

        return $batch;
    }
}
