<?php

namespace App\Realms;

use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * The realms a user may switch to, by the same rule as RealmAccess: all for global admins, otherwise memberships.
 */
class AccessibleRealms
{
    /**
     * The realms the user may be in, ordered by name.
     *
     * @return Collection<int, Realm>
     */
    public function for(User $user): Collection
    {
        $query = Realm::query()->orderBy('name');

        if (! $user->is_global_admin) {
            $query->whereIn('id', RealmMembership::where('user_id', $user->id)->select('realm_id'));
        }

        return $query->get();
    }
}
