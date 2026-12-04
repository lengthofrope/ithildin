<?php

namespace App\Graph;

use App\Models\Note;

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
     * Remove the note and chunk nodes of one realm, or of every realm.
     */
    public function clear(?int $realmId = null): void
    {
        $this->connection->client()->run(
            'MATCH (n) WHERE (n:Note OR n:NoteChunk) AND ($realmId IS NULL OR n.realm_id = $realmId) DETACH DELETE n',
            ['realmId' => $realmId],
        );
    }
}
