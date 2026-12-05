<?php

namespace App\RealmLinks;

use App\Graph\GraphAmendments;
use App\Graph\GraphWriteRefused;
use App\Models\Realm;
use App\Models\RealmLink;
use App\Models\SameAsProposal;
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
     * @param GraphAmendments $amendments the only recorder of graph amendments
     */
    public function __construct(private readonly GraphAmendments $amendments)
    {
    }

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
     * Queue the SAME_AS proposals of an active link again, so nodes created after linking get proposed; decided pairs stay skipped.
     *
     * @throws AuthorizationException when the actor is not a global admin
     * @throws RealmLinkRefused when the link is no longer active
     */
    public function propose(User $actor, RealmLink $link): void
    {
        $this->authorize($actor);

        if (! $link->refresh()->isActive()) {
            throw new RealmLinkRefused("Realm link {$link->id} is no longer active.");
        }

        ProposeSameAs::dispatch($link->id);
    }

    /**
     * Unlink the realms: mark the link unlinked and record the unlink amendment that closes every SAME_AS of the link, all or nothing; its open proposals can no longer be decided.
     *
     * @throws AuthorizationException when the actor is not a global admin
     * @throws RealmLinkRefused when the link is no longer active
     */
    public function unlink(User $actor, RealmLink $link): void
    {
        $this->authorize($actor);

        DB::transaction(function () use ($actor, $link): void {
            $locked = RealmLink::query()->whereKey($link->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isActive()) {
                throw new RealmLinkRefused("Realm link {$locked->id} is already unlinked.");
            }

            $now = now()->toImmutable();
            $locked->update(['unlinked_by' => $actor->id, 'unlinked_at' => $now]);
            $this->amendments->unlink($actor, $locked, $now);
        });

        $link->refresh();
    }

    /**
     * Approve an open proposal of an active link: record the same_as amendment that writes the SAME_AS edge and mark the proposal approved, all or nothing.
     *
     * @throws AuthorizationException when the actor is not a global admin
     * @throws RealmLinkRefused when the proposal is already decided or its link is no longer active
     * @throws GraphWriteRefused when the graph refuses the edge, such as a node no longer in the graph
     */
    public function approve(User $actor, SameAsProposal $proposal): void
    {
        $this->decide($actor, $proposal, SameAsProposal::APPROVED, function (RealmLink $link, SameAsProposal $open) use ($actor): void {
            $this->amendments->sameAs($actor, $link, $open->node_a_id, $open->node_b_id);
        });
    }

    /**
     * Reject an open proposal of an active link; nothing is written to the graph.
     *
     * @throws AuthorizationException when the actor is not a global admin
     * @throws RealmLinkRefused when the proposal is already decided or its link is no longer active
     */
    public function reject(User $actor, SameAsProposal $proposal): void
    {
        $this->decide($actor, $proposal, SameAsProposal::REJECTED);
    }

    /**
     * Decide an open proposal under row locks of its link and itself, so a concurrent unlink or decision waits; the graph change runs first and its refusal leaves the proposal open.
     *
     * @param (callable(RealmLink, SameAsProposal): void)|null $change the graph change of the decision
     */
    private function decide(User $actor, SameAsProposal $proposal, string $status, ?callable $change = null): void
    {
        $this->authorize($actor);

        DB::transaction(function () use ($actor, $proposal, $status, $change): void {
            $link = RealmLink::query()->whereKey($proposal->realm_link_id)->lockForUpdate()->firstOrFail();
            $open = SameAsProposal::query()->whereKey($proposal->id)->lockForUpdate()->firstOrFail();

            if ($open->status !== SameAsProposal::OPEN) {
                throw new RealmLinkRefused("Proposal {$open->id} is already {$open->status}.");
            }

            if (! $link->isActive()) {
                throw new RealmLinkRefused("The realms of proposal {$open->id} are no longer linked.");
            }

            if ($change !== null) {
                $change($link, $open);
            }

            $open->update(['status' => $status, 'decided_by' => $actor->id, 'decided_at' => now()]);
        });

        $proposal->refresh();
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
