<?php

namespace App\Enrichment;

use App\Graph\EntitiesWritten;
use App\Graph\Neo4jConnection;
use App\Graph\NodeRedirects;
use App\Models\Enrichment;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;

/**
 * Queues the enrichment of written works and artists: one row per entity, active source and external id, and one job for every row that did not exist yet.
 * As a listener it runs once the surrounding database transaction has committed, so a failure here can never roll back the note, fact or review whose graph write already committed.
 */
class QueueEnrichment implements ShouldHandleEventsAfterCommit
{
    /**
     * @param EnrichmentSettings $settings whether enrichment and each source are switched on
     * @param EnrichmentSources $sources the client of every source, which knows what it can enrich
     * @param Neo4jConnection $connection the app's Neo4j client binding
     * @param NodeRedirects $redirects where merged nodes live on
     */
    public function __construct(
        private readonly EnrichmentSettings $settings,
        private readonly EnrichmentSources $sources,
        private readonly Neo4jConnection $connection,
        private readonly NodeRedirects $redirects,
    ) {
    }

    /**
     * Queue every eligible entity among the written nodes, each under the survivor it was merged into.
     */
    public function handle(EntitiesWritten $event): void
    {
        if (! $this->settings->isEnabled()) {
            return;
        }

        $redirects = $this->redirects->resolve($event->realmId, $event->nodeIds);
        $nodeIds = array_values(array_unique(array_map(fn (string $id) => $redirects[$id] ?? $id, $event->nodeIds)));

        $this->queueAll($event->realmId, $nodeIds);
    }

    /**
     * Queue every eligible entity among the nodes of the realm as a system step, without a requesting user; returns the rows that are new, none while enrichment is switched off.
     *
     * @param list<string>|null $nodeIds the nodes to look at, or null for every node of the realm
     * @return list<Enrichment>
     */
    public function queueAll(int $realmId, ?array $nodeIds): array
    {
        if (! $this->settings->isEnabled()) {
            return [];
        }

        $queued = [];

        foreach ($this->eligible($realmId, $nodeIds) as $node) {
            foreach ($node['external_ids'] as $externalId) {
                $row = $this->queue($realmId, $node, $externalId);

                if ($row !== null) {
                    $queued[] = $row;
                }
            }
        }

        return $queued;
    }

    /**
     * Queue the failed and skipped rows of the realm again with their attempts reset, and dispatch a job for each; a row whose status changed meanwhile is left alone. Returns the re-queued rows.
     *
     * @return list<Enrichment>
     */
    public function retry(int $realmId): array
    {
        $retryable = [EnrichmentStatus::Failed, EnrichmentStatus::Skipped];
        $rows = Enrichment::query()
            ->where('realm_id', $realmId)
            ->whereIn('status', $retryable)
            ->orderBy('id')
            ->get();
        $requeued = [];

        foreach ($rows as $row) {
            $updated = Enrichment::query()
                ->whereKey($row->id)
                ->whereIn('status', $retryable)
                ->update(['status' => EnrichmentStatus::Queued, 'reason' => null, 'attempts' => 0]);

            if ($updated === 0) {
                continue;
            }

            EnrichEntity::dispatch($row->id);
            $requeued[] = $row->refresh();
        }

        return $requeued;
    }

    /**
     * Create the row for one external id when its source is active and enriches the node, and dispatch its job when the row is new.
     *
     * @param array{id: string, label: string, kind: string|null} $node
     */
    private function queue(int $realmId, array $node, string $externalId): ?Enrichment
    {
        [$prefix, $value] = array_pad(explode(':', $externalId, 2), 2, '');
        $source = EnrichmentSource::tryFrom($prefix);

        if ($source === null || $value === '' || ! $this->settings->isActive($source) || ! $this->sources->client($source)->supports($node['label'], $node['kind'])) {
            return null;
        }

        $row = Enrichment::query()->createOrFirst(
            ['realm_id' => $realmId, 'node_id' => $node['id'], 'source' => $source, 'external_id' => $value],
            ['label' => $node['label']],
        );

        if (! $row->wasRecentlyCreated) {
            return null;
        }

        EnrichEntity::dispatch($row->id);

        return $row;
    }

    /**
     * The works and artists among the nodes of the realm that enrichment did not create, with their external ids.
     *
     * @param list<string>|null $nodeIds
     * @return list<array{id: string, label: string, kind: string|null, external_ids: list<string>}>
     */
    private function eligible(int $realmId, ?array $nodeIds): array
    {
        if ($nodeIds === []) {
            return [];
        }

        $rows = $this->connection->client()->run(
            'MATCH (n {realm_id: $realmId}) WHERE ($ids IS NULL OR n.id IN $ids) AND (n:Work OR n:Artist) '
            .'AND n.created_by_enrichment IS NULL AND size(coalesce(n.external_ids, [])) > 0 '
            .'RETURN n.id AS id, labels(n)[0] AS label, n.kind AS kind, n.external_ids AS external_ids ORDER BY id',
            ['realmId' => $realmId, 'ids' => $nodeIds],
        );

        return $rows->map(fn ($row) => [
            'id' => $row->get('id'),
            'label' => $row->get('label'),
            'kind' => $row->get('kind'),
            'external_ids' => array_values(array_map('strval', $row->get('external_ids')->toArray())),
        ])->toArray();
    }
}
