<?php

namespace App\Enrichment;

use App\Enrichment\Exceptions\SourceFailure;
use App\Graph\GraphWriter;
use App\Graph\Neo4jConnection;
use App\Models\Enrichment;
use Carbon\CarbonImmutable;

/**
 * Runs one enrichment: asks the source, keeps what the ontology allows, resolves it in the realm, stores the result and writes it through the single write path.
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
     */
    public function __construct(
        private readonly EnrichmentSources $sources,
        private readonly EnrichmentOntologyFilter $filter,
        private readonly EnrichmentResolver $resolver,
        private readonly EnrichmentWrites $writes,
        private readonly GraphWriter $writer,
        private readonly Neo4jConnection $connection,
    ) {
    }

    /**
     * Enrich the entity of the row and mark it done.
     *
     * @throws SourceFailure when the source is inactive, rate limited, unknown about the id or gave no usable answer; the row and the graph are left as they were
     */
    public function enrich(Enrichment $enrichment): void
    {
        $node = $this->node($enrichment);

        if ($node['created_by_enrichment'] !== null) {
            $this->skip($enrichment, 'depth');

            return;
        }

        $result = $this->sources->client($enrichment->source)->lookup($enrichment->realm, $node['label'], $enrichment->external_id, $node['kind']);
        $filtered = $this->filter->filter($enrichment->source, $enrichment->external_id, $node['label'], $result);

        $enrichment->fill([
            'result' => $this->resolver->resolve($enrichment->realm, $enrichment->source, $filtered->related),
            'dropped' => $filtered->dropped,
            'written_at' => CarbonImmutable::now(),
        ]);

        $this->writer->write($this->writes->forEnrichment($enrichment));

        $enrichment->fill(['status' => EnrichmentStatus::Done, 'reason' => null])->save();
    }

    /**
     * Mark the row skipped with the reason, writing nothing.
     */
    private function skip(Enrichment $enrichment, string $reason): void
    {
        $enrichment->fill(['status' => EnrichmentStatus::Skipped, 'reason' => $reason])->save();
    }

    /**
     * The label and kind of the enriched node and the enrichment that created it, if one did.
     *
     * @return array{label: string, kind: string|null, created_by_enrichment: int|null}
     */
    private function node(Enrichment $enrichment): array
    {
        $row = $this->connection->client()->run(
            'MATCH (n {id: $id, realm_id: $realmId}) WHERE NOT n:Note RETURN labels(n)[0] AS label, n.kind AS kind, n.created_by_enrichment AS created_by_enrichment',
            ['id' => $enrichment->node_id, 'realmId' => $enrichment->realm_id],
        )->first();

        return ['label' => $row->get('label'), 'kind' => $row->get('kind'), 'created_by_enrichment' => $row->get('created_by_enrichment')];
    }
}
