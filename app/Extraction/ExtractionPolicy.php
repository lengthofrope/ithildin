<?php

namespace App\Extraction;

use App\Models\Extraction;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteOrigin;
use App\Realms\RealmAccess;

/**
 * Who may see and decide on the proposals of an extraction: the note's author while they may write in the realm, the realm admins of the note's realm and global admins; a member's correction of a fact about themselves only realm and global admins.
 */
class ExtractionPolicy
{
    /**
     * @param RealmAccess $access the rule for who may be in which realm with which role
     */
    public function __construct(private readonly RealmAccess $access)
    {
    }

    /**
     * Whether the user may see the extraction and its proposals.
     */
    public function view(User $user, Extraction $extraction): bool
    {
        return $this->mayReview($user, $extraction);
    }

    /**
     * Whether the user may approve, edit, link or reject the extraction's proposals.
     */
    public function decide(User $user, Extraction $extraction): bool
    {
        return $this->mayReview($user, $extraction);
    }

    /**
     * Whether the user reviews the extractions of every note of the realm: its realm admins and global admins.
     */
    public function reviewsEveryNote(User $user, Realm $realm): bool
    {
        return $this->access->mayManageMembers($user, $realm);
    }

    /**
     * Whether the user reviews the extractions of their own notes in the realm: while they may write there.
     */
    public function reviewsOwnNotes(User $user, Realm $realm): bool
    {
        return $this->access->mayWrite($user, $realm);
    }

    /**
     * The one review rule: managers of the realm, or the note's author with write access to it unless the note is a correction.
     */
    private function mayReview(User $user, Extraction $extraction): bool
    {
        $realm = $extraction->realm;

        if ($this->reviewsEveryNote($user, $realm)) {
            return true;
        }

        $note = $extraction->note;

        return $note->origin !== NoteOrigin::Correction && $note->author_id === $user->id && $this->reviewsOwnNotes($user, $realm);
    }
}
