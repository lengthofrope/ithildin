<?php

namespace App\Http\Controllers\Graph;

use App\Models\Realm;
use App\Realms\ActiveRealmResolver;
use App\Realms\RealmAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

/**
 * Resolves the active realm of the signed-in user and refuses everyone who may not write in it, before any input is validated.
 */
trait ResolvesWritableRealm
{
    /**
     * The active realm of the signed-in user.
     *
     * @throws AuthorizationException when there is no realm or the user may not write in it
     */
    private function writableRealm(Request $request, ActiveRealmResolver $resolver, RealmAccess $access): Realm
    {
        $realm = $resolver->resolve($request->user());

        if ($realm === null || ! $access->mayWrite($request->user(), $realm)) {
            throw new AuthorizationException('You may not write in this realm.');
        }

        return $realm;
    }
}
