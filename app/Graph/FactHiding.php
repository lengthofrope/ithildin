<?php

namespace App\Graph;

use App\Models\GraphAmendment;
use App\Models\Realm;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * A member hides a fact about themselves from everyone but themselves and admins, or shows it again, through a recorded amendment.
 */
class FactHiding
{
    /**
     * @param FactsAboutMembers $about the rule for which facts are about a member
     * @param GraphAmendments $amendments the only recorder of graph amendments
     */
    public function __construct(
        private readonly FactsAboutMembers $about,
        private readonly GraphAmendments $amendments,
    ) {
    }

    /**
     * Hide the fact about the member, so only they and admins still see it.
     *
     * @throws AuthorizationException when the fact is not about the member
     * @throws GraphWriteRefused when the fact is already hidden or cannot be hidden
     */
    public function hide(User $member, Realm $realm, string $edgeId): GraphAmendment
    {
        if ($this->about->fact($member, $realm, $edgeId)['hidden']) {
            throw new GraphWriteRefused('This fact is already hidden.');
        }

        return $this->amendments->hide($member, $realm, $edgeId, $member);
    }

    /**
     * Show the hidden fact about the member to everyone who may see it again.
     *
     * @throws AuthorizationException when the fact is not about the member
     * @throws GraphWriteRefused when the fact is not hidden
     */
    public function unhide(User $member, Realm $realm, string $edgeId): GraphAmendment
    {
        if (! $this->about->fact($member, $realm, $edgeId)['hidden']) {
            throw new GraphWriteRefused('This fact is not hidden.');
        }

        return $this->amendments->unhide($member, $realm, $edgeId);
    }
}
