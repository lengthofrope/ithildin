<?php

namespace App\Retrieval;

use App\Graph\Neo4jConnection;
use App\ModelProviders\Exceptions\ModelCallFailed;
use App\ModelProviders\ModelClientFactory;
use App\Models\Realm;
use App\Models\User;
use App\Permissions\PermissionFilter;

/**
 * Finds the notes closest in meaning to a question by exact cosine similarity over the chunks the permission filter allows (ADR-009).
 */
class NoteSearch
{
    private const QUERY = <<<'CYPHER'
        MATCH (chunk:NoteChunk)
        WHERE %s AND chunk.embedding_model_id = $modelId
        WITH chunk, 2 * vector.similarity.cosine(chunk.embedding, $vector) - 1 AS score
        WHERE score >= $minSimilarity
        ORDER BY score DESC, chunk.note_id ASC, chunk.position ASC
        WITH chunk.note_id AS noteId, head(collect({score: score, position: chunk.position, start: chunk.start, length: chunk.length})) AS best
        RETURN noteId, best
        ORDER BY best.score DESC, noteId ASC
        LIMIT $k
        CYPHER;

    /**
     * @param ModelClientFactory $models The single entry point for model clients.
     * @param PermissionFilter $permissions The single rule for which notes a user may see.
     * @param Neo4jConnection $connection The app's Neo4j client binding.
     */
    public function __construct(
        private readonly ModelClientFactory $models,
        private readonly PermissionFilter $permissions,
        private readonly Neo4jConnection $connection,
    ) {
    }

    /**
     * The top notes for the question in the realm, best first, one hit per note, none below the similarity threshold.
     *
     * @param int|null $k How many notes at most; null takes `ithildin.retrieval.top_k`.
     * @return list<NoteHit>
     *
     * @throws ModelCallFailed when the question cannot be embedded
     */
    public function search(User $user, Realm $realm, string $question, ?int $k = null): array
    {
        $client = $this->models->embeddings($realm);
        $condition = $this->permissions->cypher($user, $realm, 'chunk');

        $rows = $this->connection->client()->run(sprintf(self::QUERY, $condition->where), [
            ...$condition->parameters,
            'modelId' => $client->model()->id,
            'vector' => $client->embedQuery($question),
            'minSimilarity' => (float) config('ithildin.retrieval.min_similarity'),
            'k' => $k ?? (int) config('ithildin.retrieval.top_k'),
        ]);

        return collect($rows)->map(fn ($row): NoteHit => new NoteHit(
            $row->get('noteId'),
            (float) $row->get('best')->get('score'),
            $row->get('best')->get('position'),
            $row->get('best')->get('start'),
            $row->get('best')->get('length'),
        ))->values()->all();
    }
}
