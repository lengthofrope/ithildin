<?php

namespace App\Realms;

use App\Models\Realm;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Changes and persists the realm a user is currently working in.
 */
class ActiveRealmSwitcher
{
    /**
     * @param RealmAccess $access the rule for who may be in which realm
     */
    public function __construct(private readonly RealmAccess $access)
    {
    }

    /**
     * Persist the realm as the user's active realm.
     *
     * @throws AuthorizationException when the user may not be in the realm
     */
    public function switch(User $user, Realm $realm): void
    {
        if (! $this->access->allows($user, $realm)) {
            throw new AuthorizationException('You are not a member of this realm.');
        }

        $user->forceFill(['active_realm_id' => $realm->id])->save();
    }
}
