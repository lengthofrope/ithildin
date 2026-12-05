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
        $this->about->fact($member, $realm, $edgeId);

        return $this->amendments->hide($member, $realm, $edgeId, $member, fn () => $this->refuseUnless($member, $realm, $edgeId, false, 'This fact is already hidden.'));
    }

    /**
     * Show the hidden fact about the member to everyone who may see it again.
     *
     * @throws AuthorizationException when the fact is not about the member
     * @throws GraphWriteRefused when the fact is not hidden
     */
    public function unhide(User $member, Realm $realm, string $edgeId): GraphAmendment
    {
        $this->about->fact($member, $realm, $edgeId);

        return $this->amendments->unhide($member, $realm, $edgeId, fn () => $this->refuseUnless($member, $realm, $edgeId, true, 'This fact is not hidden.'));
    }

    /**
     * Refuse unless the fact is in the expected hidden state, read again once the edge lock is held, so a hide or show that finished meanwhile is seen.
     *
     * @throws AuthorizationException when the fact is no longer about the member
     * @throws GraphWriteRefused when the fact is not in the expected hidden state
     */
    private function refuseUnless(User $member, Realm $realm, string $edgeId, bool $hidden, string $refusal): void
    {
        if ($this->about->fact($member, $realm, $edgeId)['hidden'] !== $hidden) {
            throw new GraphWriteRefused($refusal);
        }
    }
}
