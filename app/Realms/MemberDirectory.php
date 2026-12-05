<?php

namespace App\Realms;

use App\Graph\PeopleDirectory;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Permissions\PermissionFilter;
use Illuminate\Support\Collection;

/**
 * Builds the members list of a realm for an admin: roles, sign-in method, note counts and last activity.
 */
class MemberDirectory
{
    /**
     * @param PermissionFilter $filter the single rule for which notes the viewer may count
     * @param MemberAdministration $administration the single rule for which members the viewer may change
     * @param PeopleDirectory $people the people of the realm the viewer may see
     */
    public function __construct(
        private readonly PermissionFilter $filter,
        private readonly MemberAdministration $administration,
        private readonly PeopleDirectory $people,
    ) {
    }

    /**
     * Every member of the realm, ordered by name.
     *
     * @return Collection<int, MemberRow>
     */
    public function members(User $viewer, Realm $realm): Collection
    {
        $counts = $this->noteCounts($viewer, $realm);
        $names = collect($this->people->people($viewer, $realm))->pluck('name', 'id');

        return RealmMembership::query()
            ->where('realm_id', $realm->id)
            ->with(['user' => fn ($users) => $users->withExists('webAuthnCredentials')])
            ->get()
            ->map(fn (RealmMembership $membership): MemberRow => $this->row($viewer, $realm, $membership, $counts, $names))
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }

    /**
     * Shared and private note counts per author, through the permission filter.
     *
     * @return Collection<int, Collection<string, int>>
     */
    private function noteCounts(User $viewer, Realm $realm): Collection
    {
        return $this->filter->notes($viewer, $realm)
            ->selectRaw('author_id, visibility, count(*) as total')
            ->groupBy('author_id', 'visibility')
            ->get()
            ->groupBy('author_id')
            ->map(fn (Collection $rows) => $rows->mapWithKeys(fn ($row) => [$row->visibility->value => (int) $row->total]));
    }

    /**
     * @param Collection<int, Collection<string, int>> $counts
     * @param Collection<string, string> $names person names by node id
     */
    private function row(User $viewer, Realm $realm, RealmMembership $membership, Collection $counts, Collection $names): MemberRow
    {
        $user = $membership->user;
        $own = $counts->get($user->id, collect());

        return new MemberRow(
            $user->id,
            $user->name,
            $membership->relation,
            $membership->role,
            $this->signIn($user),
            $user->isSubjectOnly(),
            $this->administration->mayChange($viewer, $user, $realm),
            $own->get(NoteVisibility::Shared->value, 0),
            $own->get(NoteVisibility::Private->value, 0),
            $user->last_active_at,
            $membership->person_node_id,
            $names->get($membership->person_node_id),
        );
    }

    /**
     * The sign-in method in words: a security key outranks an authenticator app, which outranks a password alone.
     */
    private function signIn(User $user): string
    {
        return match (true) {
            $user->isSubjectOnly() => __('No login'),
            $user->web_authn_credentials_exists => __('Security key'),
            $user->totp_confirmed_at !== null => __('Password and authenticator app'),
            default => __('Password'),
        };
    }
}
