<?php

namespace App\Graph;

use App\Models\Note;
use App\Models\Realm;

/**
 * Writes notes and their embedded chunks to Neo4j; text never leaves PostgreSQL, chunks only hold offsets.
 */
class NoteGraphWriter
{
    private const WRITE_QUERY = <<<'CYPHER'
        MERGE (n:Note {id: $note.id})
        SET n.realm_id = $note.realm_id,
            n.author_id = $note.author_id,
            n.visibility = $note.visibility,
            n.created_at = $note.created_at
        WITH n
        OPTIONAL MATCH (n)<-[:CHUNK_OF]-(old:NoteChunk)
        DETACH DELETE old
        WITH DISTINCT n
        UNWIND $chunks AS chunk
        CREATE (k:NoteChunk {
            id: $note.id + ':' + toString(chunk.position),
            note_id: $note.id,
            realm_id: $note.realm_id,
            author_id: $note.author_id,
            visibility: $note.visibility,
            position: chunk.position,
            start: chunk.start,
            length: chunk.length,
            embedding: chunk.embedding,
            embedding_model_id: $modelId
        })-[:CHUNK_OF]->(n)
        CYPHER;

    /**
     * @param Neo4jConnection $connection The app's Neo4j client binding.
     */
    public function __construct(private readonly Neo4jConnection $connection)
    {
    }

    /**
     * Merge the note node and replace its chunk nodes in one statement, so a failure leaves the previous state and a repeat is idempotent.
     *
     * @param list<array{position: int, start: int, length: int, embedding: list<float>}> $chunks
     * @param int $embeddingModelId The provider model that produced the embeddings.
     */
    public function write(Note $note, array $chunks, int $embeddingModelId): void
    {
        $this->connection->client()->run(self::WRITE_QUERY, [
            'note' => [
                'id' => $note->id,
                'realm_id' => $note->realm_id,
                'author_id' => $note->author_id,
                'visibility' => $note->visibility->value,
                'created_at' => $note->created_at->toIso8601String(),
            ],
            'chunks' => $chunks,
            'modelId' => $embeddingModelId,
        ]);
    }

    /**
     * Remove what PostgreSQL no longer backs, withdrawn notes counting as unbacked: in-scope Note nodes whose id is not a note there, chunks without a note and, without a realm, nodes of no realm.
     */
    public function prune(?int $realmId = null): void
    {
        $client = $this->connection->client();
        $noteIds = Note::query()
            ->whereNull('withdrawn_at')
            ->when($realmId !== null, fn ($query) => $query->where('realm_id', $realmId))
            ->pluck('id')
            ->all();

        $client->run(
            'MATCH (n:Note) WHERE ($realmId IS NULL OR n.realm_id = $realmId) AND NOT n.id IN $noteIds DETACH DELETE n',
            ['realmId' => $realmId, 'noteIds' => $noteIds],
        );
        $client->run(
            'MATCH (k:NoteChunk) WHERE ($realmId IS NULL OR k.realm_id = $realmId) AND NOT (k)-[:CHUNK_OF]->(:Note) DETACH DELETE k',
            ['realmId' => $realmId],
        );

        if ($realmId === null) {
            $client->run(
                'MATCH (n) WHERE (n:Note OR n:NoteChunk) AND (n.realm_id IS NULL OR NOT n.realm_id IN $realmIds) DETACH DELETE n',
                ['realmIds' => Realm::query()->pluck('id')->all()],
            );
        }
    }
}
