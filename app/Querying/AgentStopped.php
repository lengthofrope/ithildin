<?php

namespace App\Querying;

use RuntimeException;
use Throwable;

/**
 * The agent loop ended without an answer; the fallback pipeline takes over with the reason and the tool calls made so far.
 */
final class AgentStopped extends RuntimeException
{
    /**
     * @param FallbackReason $reason why the loop stopped
     * @param list<array{name: string, arguments: array<mixed>, nodes: int, edges: int, notes: int, note_ids: list<string>, error: string|null}> $toolLog the tool calls the loop made
     * @param Throwable|null $previous the failed model call, if any
     */
    public function __construct(public readonly FallbackReason $reason, public readonly array $toolLog, ?Throwable $previous = null)
    {
        parent::__construct('The agent stopped: '.$reason->value, previous: $previous);
    }
}
