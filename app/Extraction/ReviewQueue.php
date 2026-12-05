<?php

namespace App\Extraction;

use App\Models\Extraction;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteOrigin;
use App\Permissions\PermissionFilter;
use Illuminate\Database\Eloquent\Builder;

/**
 * The open extractions a user may review in a realm: proposed extractions of notes the permission filter shows them, all of them for realm admins and global admins, their own except corrections for authors who may write.
 */
class ReviewQueue
{
    /**
     * @param ExtractionPolicy $policy the rule for who reviews which notes
     * @param PermissionFilter $permissions the one rule for which notes a user may see
     */
    public function __construct(
        private readonly ExtractionPolicy $policy,
        private readonly PermissionFilter $permissions,
    ) {
    }

    /**
     * The number of open extractions the user may review in the realm.
     */
    public function count(User $user, Realm $realm): int
    {
        return $this->extractions($user, $realm)->count();
    }

    /**
     * A query for the open extractions the user may review in the realm.
     *
     * @return Builder<Extraction>
     */
    public function extractions(User $user, Realm $realm): Builder
    {
        return $this->reviewable($user, $realm, ExtractionStatus::Proposed);
    }

    /**
     * A query for the failed extractions of notes the user may review in the realm; a re-queued one is superseded and no longer listed.
     *
     * @return Builder<Extraction>
     */
    public function failed(User $user, Realm $realm): Builder
    {
        return $this->reviewable($user, $realm, ExtractionStatus::Failed);
    }

    /**
     * The extractions in the status of notes the user may review.
     *
     * @return Builder<Extraction>
     */
    private function reviewable(User $user, Realm $realm, ExtractionStatus $status): Builder
    {
        $query = Extraction::query()->where('realm_id', $realm->id)->where('status', $status->value);

        if ($this->policy->reviewsEveryNote($user, $realm)) {
            return $query->whereHas('note', fn (Builder $notes) => $this->permissions->apply($notes, $user, $realm));
        }

        if ($this->policy->reviewsOwnNotes($user, $realm)) {
            return $query->whereHas('note', fn (Builder $notes) => $this->permissions->apply($notes, $user, $realm)->where('author_id', $user->id)->where('origin', '!=', NoteOrigin::Correction->value));
        }

        return $query->whereRaw('1 = 0');
    }
}
