<?php

namespace App\Enrichment;

use App\Graph\Neo4jConnection;
use App\Models\Enrichment;
use App\Models\User;
use App\Realms\RealmAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Throwable;

/**
 * Takes the enrichment of one entity off the graph again: its edges, then the edgeless nodes of its realm that a removed enrichment created.
 */
class EnrichmentRemoval
{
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
     * Mark the enrichment removed, so no job or rebuild writes it again and no new write of its entity queues it, then delete its edges and sweep the realm's edgeless nodes created by removed enrichments in one Neo4j transaction; a node another enrichment, a note or an import still holds keeps its edges and stays. Removing a removed enrichment again repeats the sweep.
     *
     * @throws AuthorizationException when the user is neither a realm admin of the enrichment's realm nor a global admin
     * @throws EnrichmentChangeRefused when the enrichment's job is running
     */
    public function remove(User $user, Enrichment $enrichment): void
    {
        if (! $this->access->mayManageMembers($user, $enrichment->realm)) {
            throw new AuthorizationException('Only realm admins and global admins may remove an enrichment.');
        }

        $marked = Enrichment::query()
            ->whereKey($enrichment->id)
            ->where('status', '!=', EnrichmentStatus::Running->value)
            ->update(['status' => EnrichmentStatus::Removed->value, 'removed_at' => now(), 'removed_by' => $user->id]);

        if ($marked === 0) {
            throw new EnrichmentChangeRefused("Enrichment {$enrichment->id} is running; remove it once its job has finished.");
        }

        $this->removeFromGraph($enrichment);
        $enrichment->refresh();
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
