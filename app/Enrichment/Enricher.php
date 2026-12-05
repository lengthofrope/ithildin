<?php

namespace App\Enrichment;

use App\Enrichment\Exceptions\SourceFailure;
use App\Graph\GraphWriter;
use App\Graph\Neo4jConnection;
use App\Graph\NodeRedirects;
use App\Models\Enrichment;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Runs one enrichment: asks the source, keeps what the ontology allows, resolves it in the realm, stores the result first and then writes it through the single write path.
 */
class Enricher
{
    /**
     * @param  EnrichmentSources  $sources  the client of every source
     * @param  EnrichmentOntologyFilter  $filter  the ontology filter of related entities
     * @param  EnrichmentResolver  $resolver  the resolution of related entities in the realm
     * @param  EnrichmentWrites  $writes  the graph write of a stored enrichment
     * @param  GraphWriter  $writer  the single write path
     * @param  Neo4jConnection  $connection  the app's Neo4j client binding
     * @param  NodeRedirects  $redirects  where merged nodes live on
     * @param  EnrichmentSettings  $settings  whether enrichment and each source are switched on
     */
    public function __construct(
        private readonly EnrichmentSources $sources,
        private readonly EnrichmentOntologyFilter $filter,
        private readonly EnrichmentResolver $resolver,
        private readonly EnrichmentWrites $writes,
        private readonly GraphWriter $writer,
        private readonly Neo4jConnection $connection,
        private readonly NodeRedirects $redirects,
        private readonly EnrichmentSettings $settings,
    ) {
    }

    /**
     * Enrich the entity of the row (its survivor when it was merged) and mark it done; a running row that already holds a stored result replays it without asking the source, a row that is not queued or running is left alone, a missing entity, one created by enrichment, one the source does not enrich and one of a switched-off source are skipped.
     *
     * @throws SourceFailure when the source is inactive, rate limited, unknown about the id or gave no usable answer; the row and the graph are left as they were
     * @throws Throwable when the graph write fails; the graph is left as it was and the model's unsaved changes are discarded
     */
    public function enrich(Enrichment $enrichment): void
    {
        if (! in_array($enrichment->status, [EnrichmentStatus::Queued, EnrichmentStatus::Running], true)) {
            return;
        }

        if ($enrichment->status === EnrichmentStatus::Running && $enrichment->result !== null) {
            $this->write($enrichment);

            return;
        }

        $node = $this->node($enrichment);
        $client = $this->sources->client($enrichment->source);
        $reason = match (true) {
            $node === null => 'entity_missing',
            $node['created_by_enrichment'] !== null => 'depth',
            ! $this->settings->isActive($enrichment->source) => 'inactive',
            ! $client->supports($node['label'], $node['kind']) => 'unsupported',
            default => null,
        };

        if ($reason !== null) {
            $this->skip($enrichment, $reason);

            return;
        }

        $result = $client->lookup($enrichment->realm, $node['label'], $enrichment->external_id, $node['kind']);
        $filtered = $this->filter->filter($enrichment->source, $enrichment->external_id, $node['label'], $result);

        $enrichment->fill([
            'result' => $this->resolver->resolve($enrichment->realm, $enrichment->source, $filtered->related),
            'dropped' => $filtered->dropped,
        ]);
        $enrichment->written_at ??= CarbonImmutable::now();
        $enrichment->save();

        $this->write($enrichment);
    }

    /**
     * Write the stored result through the single write path and mark the row done; on a failure the model's unsaved changes are discarded.
     *
     * @throws Throwable when the graph write fails; the graph is left as it was
     */
    private function write(Enrichment $enrichment): void
    {
        try {
            $this->writer->write($this->writes->forEnrichment($enrichment));
            $enrichment->fill(['status' => EnrichmentStatus::Done, 'reason' => null])->save();
        } catch (Throwable $failure) {
            $enrichment->discardChanges();

            throw $failure;
        }
    }

    /**
     * Mark the row skipped with the reason, writing nothing.
     */
    private function skip(Enrichment $enrichment, string $reason): void
    {
        $enrichment->fill(['status' => EnrichmentStatus::Skipped, 'reason' => $reason])->save();
    }

    /**
     * The label and kind of the enriched node, or of its survivor when it was merged, and the enrichment that created it, if one did; null when the node is not in the realm's graph.
     *
     * @return array{label: string, kind: string|null, created_by_enrichment: int|null}|null
     */
    private function node(Enrichment $enrichment): ?array
    {
        $id = $this->redirects->resolve($enrichment->realm_id, [$enrichment->node_id])[$enrichment->node_id] ?? $enrichment->node_id;
        $rows = $this->connection->client()->run(
            'MATCH (n {id: $id, realm_id: $realmId}) WHERE NOT n:Note RETURN labels(n)[0] AS label, n.kind AS kind, n.created_by_enrichment AS created_by_enrichment',
            ['id' => $id, 'realmId' => $enrichment->realm_id],
        );

        if ($rows->isEmpty()) {
            return null;
        }

        $row = $rows->first();

        return ['label' => $row->get('label'), 'kind' => $row->get('kind'), 'created_by_enrichment' => $row->get('created_by_enrichment')];
    }
}
