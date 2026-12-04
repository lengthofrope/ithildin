<?php

namespace App\Realms;

use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;

/**
 * Determines the realm a user is working in, falling back to their default realm.
 */
class ActiveRealmResolver
{
    /**
     * @param RealmAccess $access the rule for who may be in which realm
     */
    public function __construct(private readonly RealmAccess $access)
    {
    }

    /**
     * The user's active realm when still allowed, otherwise their default realm, otherwise null.
     */
    public function resolve(User $user): ?Realm
    {
        $active = $user->active_realm_id ? Realm::find($user->active_realm_id) : null;

        if ($active !== null && $this->access->allows($user, $active)) {
            return $active;
        }

        return $this->defaultRealm($user);
    }

    /**
     * The realm of the user's default membership, if any.
     */
    private function defaultRealm(User $user): ?Realm
    {
        $membership = RealmMembership::where('user_id', $user->id)
            ->where('is_default', true)
            ->first();

        return $membership?->realm_id ? Realm::find($membership->realm_id) : null;
    }
}
