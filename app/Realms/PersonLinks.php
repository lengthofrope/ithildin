<?php

namespace App\Realms;

use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;

/**
 * Looks up which person node describes a member of a realm and which member a person node describes.
 */
class PersonLinks
{
    /**
     * The id of the person node linked to the user in the realm, or null when they have no link or no membership.
     */
    public function personOf(User $user, Realm $realm): ?string
    {
        return RealmMembership::where('user_id', $user->id)
            ->where('realm_id', $realm->id)
            ->value('person_node_id');
    }

    /**
     * The member the person node is linked to in the realm, or null when no member is linked to it.
     */
    public function memberOf(Realm $realm, string $nodeId): ?User
    {
        return RealmMembership::where('realm_id', $realm->id)
            ->where('person_node_id', $nodeId)
            ->with('user')
            ->first()
            ?->user;
    }

    /**
     * The name of the member each linked person node of the realm describes, keyed by node id.
     *
     * @return array<string, string>
     */
    public function memberNames(Realm $realm): array
    {
        return RealmMembership::where('realm_id', $realm->id)
            ->whereNotNull('person_node_id')
            ->with('user')
            ->get()
            ->mapWithKeys(fn (RealmMembership $membership) => [$membership->person_node_id => $membership->user->name])
            ->all();
    }
}
