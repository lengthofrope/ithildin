<?php

namespace App\Retrieval;

use App\Models\Note;

/**
 * Fits retrieved notes into the character budget a query model's context leaves for them (ADR-010).
 */
final readonly class ContextBudget
{
    private const CHARACTERS_PER_TOKEN = 3;

    private const RESERVE_SHARE = 0.25;

    private const MINIMUM_RESERVE_TOKENS = 1024;

    private const SEPARATOR = "\n\n";

    private const EXCERPT_MARKER = ' (excerpt)';

    /**
     * @param int $characters Characters the note blocks may take up together.
     */
    private function __construct(public int $characters)
    {
    }

    /**
     * The budget for a context size in tokens: three characters per token, minus a reserve of 25% or 1,024 tokens, whichever is larger.
     */
    public static function forContextSize(int $tokens): self
    {
        $reserve = max((int) ceil($tokens * self::RESERVE_SHARE), self::MINIMUM_RESERVE_TOKENS);

        return new self(max(0, ($tokens - $reserve) * self::CHARACTERS_PER_TOKEN));
    }

    /**
     * The budget left once the question's characters are taken from it, never below zero.
     */
    public function withoutQuestion(string $question): self
    {
        return new self(max(0, $this->characters - mb_strlen($question)));
    }

    /**
     * The note blocks within the budget, in retrieval order: whole notes while they fit, then the first that does not cut to a window around its best chunk when that chunk fits and labelled as an excerpt, the top note always; the hits are the ones that made it in.
     *
     * @param list<NoteHit> $hits
     * @param array<string, Note> $notes
     * @return array{context: string, hits: list<NoteHit>}
     */
    public function fit(array $hits, array $notes): array
    {
        $blocks = [];
        $kept = [];
        $remaining = $this->characters;

        foreach ($hits as $hit) {
            $label = "[{$hit->noteId}]\n";
            $room = $remaining - mb_strlen($label) - ($blocks === [] ? 0 : mb_strlen(self::SEPARATOR));
            $text = $notes[$hit->noteId]->text;

            if (mb_strlen($text) > $room) {
                $label = "[{$hit->noteId}]".self::EXCERPT_MARKER."\n";
                $room -= mb_strlen(self::EXCERPT_MARKER);
                if ($hit->chunkLength <= $room || $blocks === []) {
                    $blocks[] = $label.$this->window($text, $hit, max($room, $hit->chunkLength));
                    $kept[] = $hit;
                }

                break;
            }

            $blocks[] = $label.$text;
            $kept[] = $hit;
            $remaining = $room - mb_strlen($text);
        }

        return ['context' => implode(self::SEPARATOR, $blocks), 'hits' => $kept];
    }

    /**
     * The part of the text of the given length centred on the hit's best chunk, moved inward at either end of the text.
     */
    private function window(string $text, NoteHit $hit, int $length): string
    {
        $start = $hit->chunkStart - intdiv($length - $hit->chunkLength, 2);
        $start = max(0, min($start, mb_strlen($text) - $length));

        return mb_substr($text, $start, $length);
    }
}
