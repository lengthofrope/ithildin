<?php

namespace App\Http\Controllers\Admin;

use App\Models\Realm;
use App\Realms\ActiveRealmResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

/**
 * Resolves the realm an admin action applies to: always the signed-in user's active realm.
 */
trait ResolvesManagedRealm
{
    /**
     * The active realm of the signed-in user.
     *
     * @throws AuthorizationException when the user has no active realm
     */
    private function managedRealm(Request $request, ActiveRealmResolver $resolver): Realm
    {
        return $resolver->resolve($request->user())
            ?? throw new AuthorizationException('There is no realm to administer.');
    }
}
