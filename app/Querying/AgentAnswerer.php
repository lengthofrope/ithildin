<?php

namespace App\Querying;

use App\ModelProviders\ModelClientFactory;
use App\ModelProviders\ModelRole;
use App\Models\Realm;
use App\Models\User;
use App\Retrieval\CouldNotAnswer;
use RuntimeException;

/**
 * Answers a question in a realm through the agent loop when the query model can call tools, and through the fixed fallback pipeline otherwise or when the loop stops.
 */
class AgentAnswerer
{
    /**
     * @param ModelClientFactory $models the single entry point for model clients
     * @param AgentLoop $loop the own agent loop
     * @param FallbackPipeline $fallback the fixed search and one-hop pipeline
     */
    public function __construct(
        private readonly ModelClientFactory $models,
        private readonly AgentLoop $loop,
        private readonly FallbackPipeline $fallback,
    ) {
    }

    /**
     * Answer the question for the user in the realm, with the earlier turns of the session as context.
     *
     * @param list<array{question: string, answer: string}> $history earlier turns, oldest first
     *
     * @throws CouldNotAnswer when the realm has no usable query model (not configured, lacking a capability or refused) or the fallback cannot answer either
     */
    public function ask(User $user, Realm $realm, string $question, array $history = []): QueryAnswer
    {
        $context = new ToolContext($user, $realm);

        try {
            $client = $this->models->chat(ModelRole::Query, $realm);
        } catch (RuntimeException $failure) {
            throw CouldNotAnswer::callFailed($failure);
        }

        if (! $client->supportsTools()) {
            return $this->fallback->answer($context, $client, $question, FallbackReason::NoToolCalling);
        }

        try {
            return $this->loop->run($context, $client, $question, $history);
        } catch (AgentStopped $stopped) {
            return $this->fallback->answer($context, $client, $question, $stopped->reason, $stopped->toolLog);
        }
    }
}
