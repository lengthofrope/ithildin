<?php

namespace App\ModelProviders;

/**
 * The model's reply to a conversation with tools: its text content and the tool calls it asked for.
 */
final readonly class ToolChatReply
{
    /**
     * Create the reply.
     *
     * @param  list<ToolCall>  $toolCalls
     */
    public function __construct(
        public string $content,
        public array $toolCalls = [],
    ) {
    }

    /**
     * Whether the model asked for at least one tool call.
     */
    public function hasToolCalls(): bool
    {
        return $this->toolCalls !== [];
    }
}
