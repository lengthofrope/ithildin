<?php

namespace App\Enrichment;

use App\Graph\Neo4jConnection;
use App\Models\Enrichment;
use App\Models\User;
use App\Realms\RealmAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Throwable;

/**
 * Takes the enrichment of one entity off the graph again (its edges, then the edgeless nodes of its realm that a removed enrichment created) and queues an enrichment that was removed or did not succeed again.
 */
class EnrichmentRemoval
{
    private const array REENRICHABLE = [
        EnrichmentStatus::Removed,
        EnrichmentStatus::Failed,
        EnrichmentStatus::NotFound,
        EnrichmentStatus::Skipped,
    ];

    /**
     * @param  RealmAccess  $access  the rule for who may manage which realm
     * @param  Neo4jConnection  $connection  the app's Neo4j client binding
     */
    public function __construct(
        private readonly RealmAccess $access,
        private readonly Neo4jConnection $connection,
    ) {
    }

    /**
     * Mark the enrichment removed, so no job or rebuild writes it again and no new write of its entity queues it, then delete its edges and sweep the realm's edgeless nodes created by removed enrichments in one Neo4j transaction; a node another enrichment, a note or an import still holds keeps its edges and stays. Removing a removed enrichment again repeats the sweep and keeps who removed it first and when.
     *
     * @throws AuthorizationException when the user is neither a realm admin of the enrichment's realm nor a global admin
     * @throws EnrichmentChangeRefused when the enrichment's job is running
     */
    public function remove(User $user, Enrichment $enrichment): void
    {
        $this->authorize($user, $enrichment, 'remove');

        $marked = Enrichment::query()
            ->whereKey($enrichment->id)
            ->whereNotIn('status', [EnrichmentStatus::Running->value, EnrichmentStatus::Removed->value])
            ->update(['status' => EnrichmentStatus::Removed->value, 'removed_at' => now(), 'removed_by' => $user->id]);

        if ($marked === 0 && $enrichment->fresh()?->status !== EnrichmentStatus::Removed) {
            throw new EnrichmentChangeRefused("Enrichment {$enrichment->id} is running; remove it once its job has finished.");
        }

        $this->removeFromGraph($enrichment);
        $enrichment->refresh();
    }

    /**
     * Turn a removed, failed, not found or skipped enrichment back into a queued one with a fresh count of attempts, no stored result and no first written time, so the source is asked again and its facts are valid from when they are written anew, and dispatch its job.
     *
     * @throws AuthorizationException when the user is neither a realm admin of the enrichment's realm nor a global admin
     * @throws EnrichmentChangeRefused when the enrichment is queued, running or done
     */
    public function reenrich(User $user, Enrichment $enrichment): void
    {
        $this->authorize($user, $enrichment, 'enrich again');

        $queued = Enrichment::query()
            ->whereKey($enrichment->id)
            ->whereIn('status', array_map(fn (EnrichmentStatus $status) => $status->value, self::REENRICHABLE))
            ->update(['status' => EnrichmentStatus::Queued->value, 'reason' => null, 'attempts' => 0, 'removed_at' => null, 'removed_by' => null, 'result' => null, 'dropped' => null, 'written_at' => null]);

        if ($queued === 0) {
            throw new EnrichmentChangeRefused("Enrichment {$enrichment->id} is {$enrichment->fresh()->status->value}; only a removed, failed, not found or skipped enrichment can be enriched again.");
        }

        $enrichment->refresh();
        EnrichEntity::dispatch($enrichment->id);
    }

    /**
     * Throw unless the user may manage the enrichment's realm.
     *
     * @throws AuthorizationException
     */
    private function authorize(User $user, Enrichment $enrichment, string $action): void
    {
        if (! $this->access->mayManageMembers($user, $enrichment->realm)) {
            throw new AuthorizationException("Only realm admins and global admins may {$action} an enrichment.");
        }
    }

    /**
     * Delete the enrichment's edges, then the realm's edgeless nodes created by any removed enrichment of the realm, in one Neo4j transaction.
     */
    private function removeFromGraph(Enrichment $enrichment): void
    {
        $parameters = [
            'enrichmentId' => $enrichment->id,
            'realmId' => $enrichment->realm_id,
            'sweptEnrichmentIds' => Enrichment::query()->where('realm_id', $enrichment->realm_id)->where('status', EnrichmentStatus::Removed->value)->pluck('id')->all(),
        ];
        $tx = $this->connection->client()->beginTransaction();

        try {
            $tx->run('MATCH ()-[r {enrichment_id: $enrichmentId, realm_id: $realmId}]->() DELETE r', $parameters);
            $tx->run('MATCH (n {realm_id: $realmId}) WHERE n.created_by_enrichment IN $sweptEnrichmentIds AND NOT (n)--() DELETE n', $parameters);
            $tx->commit();
        } catch (Throwable $e) {
            if (! $tx->isFinished()) {
                $tx->rollback();
            }

            throw $e;
        }
    }
}
