<?php

namespace App\Realms;

use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * The single rule for whether a user may be in a realm and which role they hold there:
 * global admins may always be in a realm, others by membership.
 */
class RealmAccess
{
    /**
     * Whether the user may be in the realm.
     */
    public function allows(User $user, Realm $realm): bool
    {
        return $user->is_global_admin || $this->membership($user, $realm)->exists();
    }

    /**
     * The role the user holds in the realm through their membership, or null without one.
     */
    public function role(User $user, Realm $realm): ?RealmRole
    {
        return $this->membership($user, $realm)->value('role');
    }

    /**
     * Whether the user may write notes in the realm: contributors, realm admins and global admins.
     */
    public function mayWrite(User $user, Realm $realm): bool
    {
        return $user->is_global_admin
            || in_array($this->role($user, $realm), [RealmRole::Contributor, RealmRole::RealmAdmin], true);
    }

    /**
     * Whether the user may manage the members of the realm: its realm admins and global admins.
     */
    public function mayManageMembers(User $user, Realm $realm): bool
    {
        return $user->is_global_admin || $this->role($user, $realm) === RealmRole::RealmAdmin;
    }

    /**
     * The query for the user's membership of the realm.
     *
     * @return Builder<RealmMembership>
     */
    private function membership(User $user, Realm $realm): Builder
    {
        return RealmMembership::where('user_id', $user->id)->where('realm_id', $realm->id);
    }
}
