<?php

namespace App\Permissions;

use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\RealmAccess;
use Illuminate\Database\Eloquent\Builder;

/**
 * The single rule for which notes a user may see: realm access first, then shared notes, own private notes, and everything for global admins.
 */
class PermissionFilter
{
    /**
     * @param RealmAccess $access the rule for who may be in which realm
     */
    public function __construct(private readonly RealmAccess $access)
    {
    }

    /**
     * A note query limited to what the user may see in the realm.
     *
     * @return Builder<Note>
     */
    public function notes(User $user, Realm $realm): Builder
    {
        return $this->apply(Note::query(), $user, $realm);
    }

    /**
     * Constrain a note query to what the user may see in the realm, grouped apart from any orWhere already on it.
     *
     * @param Builder<Note> $query
     * @return Builder<Note>
     */
    public function apply(Builder $query, User $user, Realm $realm): Builder
    {
        $allowed = $this->access->allows($user, $realm);

        return $query->withGlobalScope(self::class, function (Builder $scoped) use ($allowed, $user, $realm): void {
            $this->constrain($scoped, $allowed, $user, $realm);
        });
    }

    /**
     * Add the realm and visibility constraints, or match nothing when the user may not be in the realm.
     *
     * @param Builder<Note> $query
     */
    private function constrain(Builder $query, bool $allowed, User $user, Realm $realm): void
    {
        if (! $allowed) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where('notes.realm_id', $realm->id);

        if ($user->is_global_admin) {
            return;
        }

        $query->where(function (Builder $visible) use ($user): void {
            $visible->where('notes.visibility', NoteVisibility::Shared->value)
                ->orWhere('notes.author_id', $user->id);
        });
    }
}
