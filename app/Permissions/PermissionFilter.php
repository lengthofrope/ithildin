<?php

namespace App\Permissions;

use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\RealmAccess;
use App\Realms\RealmRole;
use Illuminate\Database\Eloquent\Builder;

/**
 * The single rule for which notes a user may see in a realm: nothing without realm access, only own notes for `reader_own`,
 * shared plus own notes for `reader_all` and `contributor`, and every note for realm admins and global admins; withdrawn notes
 * are invisible to everyone.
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
        $role = $this->access->role($user, $realm);

        return $query->withGlobalScope(self::class, function (Builder $scoped) use ($allowed, $role, $user, $realm): void {
            $this->constrain($scoped, $allowed, $role, $user, $realm);
        });
    }

    /**
     * The same rule as a Cypher condition on a node or relationship alias that carries `realm_id`, `visibility` and `author_id`,
     * such as a note chunk or a graph edge, which inherits them from its source note or import batch; an alias with a
     * `withdrawn_at` is hidden, and so is one not valid at the asked moment or period (default now). An alias with a
     * `hidden_for` is visible only to that user and to realm and global admins. A cross-realm edge (one with `linked_realm_id`)
     * never passes; only code that crosses on purpose, such as `PersonFacts`, follows it with its own checks.
     *
     * @param Validity|null $validity the moment or period the read asks about; now when null
     *
     * @throws \InvalidArgumentException when the alias is not a plain identifier, since it is written into the query text
     */
    public function cypher(User $user, Realm $realm, string $alias, ?Validity $validity = null): CypherCondition
    {
        $this->assertAlias($alias);

        if (! $this->access->allows($user, $realm)) {
            return new CypherCondition('(false)', []);
        }

        return $this->withValidity($this->roleCondition($user, $realm, $alias), $alias, $validity ?? Validity::now());
    }

    /**
     * A Cypher condition on a graph node alias: the node is in the realm and valid, and at least one of its edges passes the
     * edge condition of {@see cypher()} for the same moment or period, so a node reached only through edges the user may
     * not see, or that do not hold then, stays hidden.
     *
     * @param Validity|null $validity the moment or period the read asks about; now when null
     *
     * @throws \InvalidArgumentException when the alias is not a plain identifier, since it is written into the query text
     */
    public function visibleNode(User $user, Realm $realm, string $nodeAlias, ?Validity $validity = null): CypherCondition
    {
        $this->assertAlias($nodeAlias);

        if (! $this->access->allows($user, $realm)) {
            return new CypherCondition('(false)', []);
        }

        $validity ??= Validity::now();
        $edgeAlias = "{$nodeAlias}_permission_edge";
        $edge = $this->cypher($user, $realm, $edgeAlias, $validity);
        $node = $validity->cypher($nodeAlias);

        return new CypherCondition(
            "({$nodeAlias}.realm_id = \$permission_realm_id AND {$node->where} AND EXISTS { MATCH ({$nodeAlias})-[{$edgeAlias}]-() WHERE {$edge->where} })",
            [...$edge->parameters, ...$node->parameters],
        );
    }

    /**
     * The realm, role, cross-realm and hidden-edge part of {@see cypher()} for a user with access to the realm.
     */
    private function roleCondition(User $user, Realm $realm, string $alias): CypherCondition
    {
        $role = $this->access->role($user, $realm);

        if ($user->is_global_admin || $role === RealmRole::RealmAdmin) {
            return new CypherCondition("({$alias}.realm_id = \$permission_realm_id AND {$alias}.withdrawn_at IS NULL AND {$alias}.linked_realm_id IS NULL)", [
                'permission_realm_id' => $realm->id,
            ]);
        }

        $realmOnly = "{$alias}.realm_id = \$permission_realm_id AND {$alias}.withdrawn_at IS NULL AND {$alias}.linked_realm_id IS NULL"
            ." AND coalesce({$alias}.hidden_for, \$permission_user_id) = \$permission_user_id";

        if ($role === RealmRole::ReaderOwn) {
            return new CypherCondition("({$realmOnly} AND {$alias}.author_id = \$permission_user_id)", [
                'permission_realm_id' => $realm->id,
                'permission_user_id' => $user->id,
            ]);
        }

        return new CypherCondition(
            "({$realmOnly} AND ({$alias}.visibility = \$permission_shared OR {$alias}.author_id = \$permission_user_id))",
            [
                'permission_realm_id' => $realm->id,
                'permission_shared' => NoteVisibility::Shared->value,
                'permission_user_id' => $user->id,
            ],
        );
    }

    /**
     * Join the validity condition on the alias to a condition.
     */
    private function withValidity(CypherCondition $condition, string $alias, Validity $validity): CypherCondition
    {
        $valid = $validity->cypher($alias);

        return new CypherCondition("({$condition->where} AND {$valid->where})", [...$condition->parameters, ...$valid->parameters]);
    }

    /**
     * Refuse an alias that is not a plain Cypher identifier.
     *
     * @throws \InvalidArgumentException when the alias could break out of the query text it is written into
     */
    private function assertAlias(string $alias): void
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias) !== 1) {
            throw new \InvalidArgumentException("Invalid Cypher alias [{$alias}].");
        }
    }

    /**
     * Add the realm and role constraints, or match nothing when the user may not be in the realm.
     *
     * @param Builder<Note> $query
     */
    private function constrain(Builder $query, bool $allowed, ?RealmRole $role, User $user, Realm $realm): void
    {
        if (! $allowed) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where('notes.realm_id', $realm->id)->whereNull('notes.withdrawn_at');

        if ($user->is_global_admin || $role === RealmRole::RealmAdmin) {
            return;
        }

        if ($role === RealmRole::ReaderOwn) {
            $query->where('notes.author_id', $user->id);

            return;
        }

        $query->where(function (Builder $visible) use ($user): void {
            $visible->where('notes.visibility', NoteVisibility::Shared->value)
                ->orWhere('notes.author_id', $user->id);
        });
    }
}
