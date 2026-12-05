<?php

namespace App\Extraction;

use App\Graph\GraphWriter;
use App\Graph\Neo4jConnection;
use App\Graph\Ontology;
use App\ModelProviders\Exceptions\ModelCallFailed;
use App\ModelProviders\Exceptions\ModelCapabilityMissing;
use App\ModelProviders\Exceptions\ModelNotConfigured;
use App\ModelProviders\ModelClientFactory;
use App\Models\Realm;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Queued job, unique per realm until it starts, that embeds the name and aliases of every entity node of a realm whose text or embeddings model changed since its last name embedding, for the cosine half of candidate lookup (ADR-019).
 */
class EmbedEntityNames implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    private const BATCH = 64;

    public int $tries = 3;

    public int $uniqueFor = 3600;

    /**
     * @param int $realmId the realm whose entity names to embed
     */
    public function __construct(public readonly int $realmId)
    {
        $this->onQueue('default');
        $this->afterCommit();
    }

    /**
     * The key that keeps a second job for the same realm off the queue while one is waiting.
     */
    public function uniqueId(): string
    {
        return (string) $this->realmId;
    }

    /**
     * Seconds to wait before the second and third attempt.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 60];
    }

    /**
     * Embed the stale names of the realm with its embeddings model and store them through the graph write path; a realm without an embeddings model, or one that no longer exists, is left alone.
     *
     * @return int the number of nodes embedded
     *
     * @throws ModelCallFailed when the model cannot be reached, so the queue retries
     */
    public function handle(ModelClientFactory $models, Neo4jConnection $connection, GraphWriter $writer, Ontology $ontology): int
    {
        $realm = Realm::query()->find($this->realmId);

        if ($realm === null) {
            return 0;
        }

        try {
            $client = $models->embeddings($realm);
        } catch (ModelNotConfigured|ModelCapabilityMissing) {
            return 0;
        }

        $modelId = $client->model()->id;
        $stale = $this->staleNames($connection, $ontology, $modelId);

        foreach (array_chunk($stale, self::BATCH) as $batch) {
            $vectors = $client->embedDocuments(array_column($batch, 'text'));
            $writer->setNameEmbeddings($this->realmId, $modelId, array_map(
                fn (array $node, array $vector): array => [...$node, 'embedding' => $vector],
                $batch,
                $vectors,
            ));
        }

        return count($stale);
    }

    /**
     * The entity nodes of the realm whose name text differs from the text last embedded or whose embedding comes from another model.
     *
     * @return list<array{id: string, text: string}>
     */
    private function staleNames(Neo4jConnection $connection, Ontology $ontology, int $modelId): array
    {
        $labels = array_values(array_filter($ontology->labels(), fn (string $label): bool => $label !== 'Note'));
        $rows = $connection->client()->run(
            'MATCH (n) WHERE n.realm_id = $realmId AND any(label IN labels(n) WHERE label IN $labels) AND coalesce(n.name, n.title) IS NOT NULL '
            .'RETURN n.id AS id, coalesce(n.name, n.title) AS name, coalesce(n.aliases, []) AS aliases, n.name_embedding_text AS text, n.name_embedding_model_id AS model ORDER BY n.id',
            ['realmId' => $this->realmId, 'labels' => $labels],
        );
        $stale = [];

        foreach ($rows as $row) {
            $text = self::text((string) $row->get('name'), $row->get('aliases')->toArray());

            if ($row->get('text') !== $text || $row->get('model') !== $modelId) {
                $stale[] = ['id' => $row->get('id'), 'text' => $text];
            }
        }

        return $stale;
    }

    /**
     * The text a node's names are embedded from: its name, then its aliases, comma separated.
     *
     * @param list<string> $aliases
     */
    public static function text(string $name, array $aliases): string
    {
        return implode(', ', array_filter(array_map('trim', [$name, ...$aliases]), fn (string $part): bool => $part !== ''));
    }
}
