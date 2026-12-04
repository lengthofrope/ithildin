<?php

namespace App\Realms;

use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The single path that creates, changes and removes memberships and moves a user's default realm.
 */
class MembershipManager
{
    /**
     * Add a user to a realm, optionally with how they relate to it; the user's first membership becomes their default.
     */
    public function add(User $user, Realm $realm, RealmRole $role, ?string $relation = null): RealmMembership
    {
        return DB::transaction(function () use ($user, $realm, $role, $relation): RealmMembership {
            $this->lockMemberships($user);

            $isFirst = ! RealmMembership::where('user_id', $user->id)->exists();

            return RealmMembership::create([
                'user_id' => $user->id,
                'realm_id' => $realm->id,
                'role' => $role,
                'is_default' => $isFirst,
                'relation' => $relation,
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
            $this->lockMemberships($user);

            $membership = $this->membership($user, $realm);

            RealmMembership::where('user_id', $user->id)
                ->where('is_default', true)
                ->where('id', '!=', $membership->id)
                ->update(['is_default' => false]);

            $membership->update(['is_default' => true]);

            return $membership;
        });
    }

    /**
     * Give the user another role in a realm they are a member of and return the role they held before.
     *
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException when the user is not a member of the realm
     */
    public function changeRole(User $user, Realm $realm, RealmRole $role): RealmRole
    {
        return DB::transaction(function () use ($user, $realm, $role): RealmRole {
            $this->lockMemberships($user);

            $membership = $this->membership($user, $realm);
            $previous = $membership->role;
            $membership->update(['role' => $role]);

            return $previous;
        });
    }

    /**
     * Remove the user from a realm and return the role they held there; when it was their default,
     * their oldest remaining membership becomes the default.
     *
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException when the user is not a member of the realm
     */
    public function remove(User $user, Realm $realm): RealmRole
    {
        return DB::transaction(function () use ($user, $realm): RealmRole {
            $this->lockMemberships($user);

            $membership = $this->membership($user, $realm);
            $membership->delete();

            if ($membership->is_default) {
                RealmMembership::where('user_id', $user->id)
                    ->orderBy('created_at')
                    ->orderBy('id')
                    ->first()
                    ?->update(['is_default' => true]);
            }

            return $membership->role;
        });
    }

    /**
     * The user's membership of the realm.
     *
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException when the user is not a member of the realm
     */
    private function membership(User $user, Realm $realm): RealmMembership
    {
        return RealmMembership::where('user_id', $user->id)
            ->where('realm_id', $realm->id)
            ->firstOrFail();
    }

    /**
     * Lock the user's row so membership changes for that user run one at a time, also when the user has none yet.
     */
    private function lockMemberships(User $user): void
    {
        User::whereKey($user->id)->lockForUpdate()->first();
    }
}
