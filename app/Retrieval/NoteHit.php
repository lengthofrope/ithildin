<?php

namespace App\Retrieval;

/**
 * One note found by a search: its id, the cosine similarity of its best chunk and that chunk's offsets in the note text.
 */
final readonly class NoteHit
{
    /**
     * @param string $noteId The note found.
     * @param float $score Cosine similarity of the best chunk to the question, from -1 to 1.
     * @param int $chunkPosition Position of the best chunk within the note.
     * @param int $chunkStart Offset of the best chunk in the note text, in multibyte characters.
     * @param int $chunkLength Length of the best chunk, in multibyte characters.
     */
    public function __construct(
        public string $noteId,
        public float $score,
        public int $chunkPosition,
        public int $chunkStart,
        public int $chunkLength,
    ) {
    }
}
