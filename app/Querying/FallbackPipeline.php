<?php

namespace App\Querying;

use App\ModelProviders\ChatClient;
use LogicException;

/**
 * The fixed search and one-hop pipeline that answers when the agent loop cannot.
 */
class FallbackPipeline
{
    /**
     * Answer the question without the agent loop.
     *
     * @param list<array{name: string, arguments: array<mixed>, nodes: int, edges: int, notes: int, error: string|null}> $toolLog the calls the agent made before it stopped
     */
    public function answer(ToolContext $context, ChatClient $client, string $question, FallbackReason $reason, array $toolLog = []): QueryAnswer
    {
        throw new LogicException('The fallback pipeline is not built yet.');
    }
}
