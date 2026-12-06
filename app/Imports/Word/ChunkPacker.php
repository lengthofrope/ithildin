<?php

namespace App\Imports\Word;

use Illuminate\Container\Attributes\Config;

/**
 * Packs paragraphs into texts of at most the maximum length, breaking on paragraph, then sentence, then character boundaries.
 */
class ChunkPacker
{
    /**
     * @param int $maxChars the longest text that may be returned, in characters
     */
    public function __construct(#[Config('ithildin.word_import.max_chars')] private readonly int $maxChars)
    {
    }

    /**
     * Join the paragraphs into texts of at most the maximum length.
     *
     * @param list<string> $paragraphs
     *
     * @return list<string>
     */
    public function pack(array $paragraphs): array
    {
        $texts = [];
        $current = '';

        foreach ($this->units($paragraphs) as $unit) {
            $candidate = $current === '' ? $unit['text'] : $current.$unit['separator'].$unit['text'];

            if (mb_strlen($candidate) <= $this->maxChars) {
                $current = $candidate;

                continue;
            }

            if ($current !== '') {
                $texts[] = $current;
            }

            $current = $unit['text'];
        }

        if ($current !== '') {
            $texts[] = $current;
        }

        return $texts;
    }

    /**
     * The paragraphs as units that each fit the maximum: whole paragraphs, or the sentences of a long one, or slices of a long sentence.
     *
     * @param list<string> $paragraphs
     *
     * @return list<array{text: string, separator: string}>
     */
    private function units(array $paragraphs): array
    {
        $units = [];

        foreach ($paragraphs as $paragraph) {
            if (mb_strlen($paragraph) <= $this->maxChars) {
                $units[] = ['text' => $paragraph, 'separator' => "\n\n"];

                continue;
            }

            $separator = "\n\n";

            foreach (preg_split('/(?<=[.!?])\s+/u', $paragraph, -1, PREG_SPLIT_NO_EMPTY) ?: [$paragraph] as $sentence) {
                foreach (mb_str_split($sentence, $this->maxChars) as $slice) {
                    $units[] = ['text' => $slice, 'separator' => $separator];
                    $separator = ' ';
                }
            }
        }

        return $units;
    }
}
