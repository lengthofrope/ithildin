<?php

namespace App\Querying;

/**
 * The answer to a question asked through the agent or its fallback: the text, the citations, how it was made and which tools ran.
 */
final readonly class QueryAnswer
{
    public const string MODE_AGENT = 'agent';

    public const string MODE_FALLBACK = 'fallback';

    /**
     * @param string $text the answer
     * @param list<Citation> $citations the nodes, edges and notes it cites, each returned by a tool call in this answer
     * @param string $mode agent or fallback
     * @param FallbackReason|null $fallbackReason why the fallback answered, null in agent mode
     * @param list<array{name: string, arguments: array<mixed>, nodes: int, edges: int, notes: int, note_ids: list<string>, error: string|null}> $toolLog every data tool call, in order
     */
    public function __construct(
        public string $text,
        public array $citations,
        public string $mode,
        public ?FallbackReason $fallbackReason,
        public array $toolLog,
    ) {
    }

    /**
     * Whether the fixed pipeline answered.
     */
    public function usedFallback(): bool
    {
        return $this->mode === self::MODE_FALLBACK;
    }

    /**
     * Whether no citation survived, so the answer is shown as having no cited sources.
     */
    public function hasNoCitedSources(): bool
    {
        return $this->citations === [];
    }
}
