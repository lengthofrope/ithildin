<?php

namespace App\Realms;

use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;

/**
 * The single rule for whether a user may be in a realm: global admins always, others by membership.
 */
class RealmAccess
{
    /**
     * Whether the user may be in the realm.
     */
    public function allows(User $user, Realm $realm): bool
    {
        return $user->is_global_admin
            || RealmMembership::where('user_id', $user->id)->where('realm_id', $realm->id)->exists();
    }
}
