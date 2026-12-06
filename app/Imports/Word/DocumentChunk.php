<?php

namespace App\Imports\Word;

/**
 * One piece of a document that becomes a note: its text, its 1-based position in the file and the heading it sits under.
 */
final readonly class DocumentChunk
{
    /**
     * @param int $position 1-based position of the chunk in the document
     * @param string|null $heading the heading the chunk belongs to, if the document has headings
     * @param string $text the chunk text, heading included
     */
    public function __construct(
        public int $position,
        public ?string $heading,
        public string $text,
    ) {
    }
}
