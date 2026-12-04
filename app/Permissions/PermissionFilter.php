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
     * The same rule as a Cypher condition on a node alias that carries `realm_id`, `visibility` and `author_id`, such as a note chunk.
     *
     * @throws \InvalidArgumentException when the alias is not a plain identifier, since it is written into the query text
     */
    public function cypher(User $user, Realm $realm, string $alias): CypherCondition
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias) !== 1) {
            throw new \InvalidArgumentException("Invalid Cypher alias [{$alias}].");
        }

        if (! $this->access->allows($user, $realm)) {
            return new CypherCondition('(false)', []);
        }

        if ($user->is_global_admin) {
            return new CypherCondition("({$alias}.realm_id = \$permission_realm_id)", [
                'permission_realm_id' => $realm->id,
            ]);
        }

        return new CypherCondition(
            "({$alias}.realm_id = \$permission_realm_id AND ({$alias}.visibility = \$permission_shared OR {$alias}.author_id = \$permission_user_id))",
            [
                'permission_realm_id' => $realm->id,
                'permission_shared' => NoteVisibility::Shared->value,
                'permission_user_id' => $user->id,
            ],
        );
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
