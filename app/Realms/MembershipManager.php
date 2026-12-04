<?php

namespace App\Realms;

use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The single path that creates memberships and moves a user's default realm.
 */
class MembershipManager
{
    /**
     * Add a user to a realm; the user's first membership becomes their default.
     */
    public function add(User $user, Realm $realm, RealmRole $role): RealmMembership
    {
        return DB::transaction(function () use ($user, $realm, $role): RealmMembership {
            $isFirst = ! RealmMembership::where('user_id', $user->id)->lockForUpdate()->exists();

            return RealmMembership::create([
                'user_id' => $user->id,
                'realm_id' => $realm->id,
                'role' => $role,
                'is_default' => $isFirst,
            ]);
        });
    }

    /**
     * Make a realm the user's default and unset the previous default atomically.
     *
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException when the user is not a member of the realm
     */
    public function setDefault(User $user, Realm $realm): RealmMembership
    {
        return DB::transaction(function () use ($user, $realm): RealmMembership {
            $membership = RealmMembership::where('user_id', $user->id)
                ->where('realm_id', $realm->id)
                ->lockForUpdate()
                ->firstOrFail();

            RealmMembership::where('user_id', $user->id)
                ->where('is_default', true)
                ->where('id', '!=', $membership->id)
                ->update(['is_default' => false]);

            $membership->update(['is_default' => true]);

            return $membership;
        });
    }
}
