<?php

namespace App\Extraction;

use App\Models\Extraction;
use App\Models\User;
use App\Realms\RealmAccess;

/**
 * Who may see and decide on the proposals of an extraction: the note's author while they may write in the realm, the realm admins of the note's realm and global admins.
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
     * The one review rule: managers of the realm, or the note's author with write access to it.
     */
    private function mayReview(User $user, Extraction $extraction): bool
    {
        $realm = $extraction->realm;

        if ($this->access->mayManageMembers($user, $realm)) {
            return true;
        }

        return $extraction->note->author_id === $user->id && $this->access->mayWrite($user, $realm);
    }
}
