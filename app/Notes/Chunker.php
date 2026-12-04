<?php

namespace App\Notes;

/**
 * Splits a note's text into overlapping chunks on word boundaries; offsets and lengths count characters.
 */
final class Chunker
{
    /**
     * @param int $size Maximum characters per chunk.
     * @param int $overlap Characters a chunk shares with its predecessor at most.
     */
    public function __construct(private readonly int $size, private readonly int $overlap)
    {
    }

    /**
     * Split the text; a short or empty text gives exactly one chunk.
     *
     * @return list<array{position: int, start: int, length: int}>
     */
    public function chunk(string $text): array
    {
        $characters = mb_str_split($text);
        $total = count($characters);
        $chunks = [];
        $start = 0;

        while (true) {
            $end = $this->end($characters, $start, $total);
            $length = $this->trimmedLength($characters, $start, $end);
            $chunks[] = ['position' => count($chunks), 'start' => $start, 'length' => $length];

            if ($end >= $total) {
                return $chunks;
            }

            $start = $this->nextStart($characters, $start, $end);
        }
    }

    /**
     * The exclusive end of the chunk that begins at the start: the last word boundary within the size, or a hard cut for a longer word.
     *
     * @param list<string> $characters
     */
    private function end(array $characters, int $start, int $total): int
    {
        $limit = $start + $this->size;

        if ($limit >= $total) {
            return $total;
        }

        for ($position = $limit; $position > $start; $position--) {
            if ($this->isSpace($characters[$position])) {
                return $position;
            }
        }

        return $limit;
    }

    /**
     * The start of the next chunk: about the overlap before the end, moved forward to the start of a word, always past the previous start.
     *
     * @param list<string> $characters
     */
    private function nextStart(array $characters, int $previousStart, int $end): int
    {
        $start = max($previousStart + 1, $end - $this->overlap);

        while ($start < $end && ! $this->isSpace($characters[$start - 1])) {
            $start++;
        }

        while ($start < count($characters) && $this->isSpace($characters[$start])) {
            $start++;
        }

        return $start;
    }

    /**
     * The length from the start to the end without trailing whitespace.
     *
     * @param list<string> $characters
     */
    private function trimmedLength(array $characters, int $start, int $end): int
    {
        while ($end > $start && $this->isSpace($characters[$end - 1])) {
            $end--;
        }

        return $end - $start;
    }

    /**
     * Whether the character is whitespace.
     */
    private function isSpace(string $character): bool
    {
        return preg_match('/^\s$/u', $character) === 1;
    }
}
