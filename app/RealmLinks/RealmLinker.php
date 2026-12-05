<?php

namespace App\RealmLinks;

use App\Models\Realm;
use App\Models\RealmLink;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Links and unlinks realms on behalf of a global admin; linking queues the SAME_AS proposals for the pair.
 */
class RealmLinker
{
    /**
     * Link two realms in id order and queue the SAME_AS proposals of the new link.
     *
     * @throws AuthorizationException when the actor is not a global admin
     * @throws RealmLinkRefused when the realms are the same or already actively linked
     */
    public function link(User $actor, Realm $first, Realm $second): RealmLink
    {
        $this->authorize($actor);

        if ($first->is($second)) {
            throw new RealmLinkRefused('A realm cannot be linked to itself.');
        }

        [$a, $b] = $first->id < $second->id ? [$first, $second] : [$second, $first];

        try {
            $link = DB::transaction(fn () => RealmLink::create([
                'realm_a_id' => $a->id,
                'realm_b_id' => $b->id,
                'linked_by' => $actor->id,
                'linked_at' => now(),
            ]));
        } catch (UniqueConstraintViolationException) {
            throw new RealmLinkRefused("Realms {$a->name} and {$b->name} are already linked.");
        }

        ProposeSameAs::dispatch($link->id);

        return $link;
    }

    /**
     * Refuse anyone but a global admin.
     *
     * @throws AuthorizationException when the actor is not a global admin
     */
    public function authorize(User $actor): void
    {
        if (! $actor->is_global_admin) {
            throw new AuthorizationException('Only global admins may link realms.');
        }
    }
}
