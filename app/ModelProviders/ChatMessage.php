<?php

namespace App\ModelProviders;

/**
 * One vendor-neutral message of a conversation with tools: system, user, assistant (optionally with tool calls) or the result of a tool call.
 */
final readonly class ChatMessage
{
    public const string SYSTEM = 'system';

    public const string USER = 'user';

    public const string ASSISTANT = 'assistant';

    public const string TOOL = 'tool';

    /**
     * Create the message; use the named constructors.
     *
     * @param  list<ToolCall>  $toolCalls
     */
    private function __construct(
        public string $role,
        public string $content,
        public array $toolCalls = [],
        public ?string $toolCallId = null,
        public ?string $toolName = null,
    ) {
    }

    /**
     * A system instruction.
     */
    public static function system(string $content): self
    {
        return new self(self::SYSTEM, $content);
    }

    /**
     * A user message.
     */
    public static function user(string $content): self
    {
        return new self(self::USER, $content);
    }

    /**
     * An assistant message, with the tool calls it asked for.
     *
     * @param  list<ToolCall>  $toolCalls
     */
    public static function assistant(string $content, array $toolCalls = []): self
    {
        return new self(self::ASSISTANT, $content, $toolCalls);
    }

    /**
     * The result of the tool call with the given id and tool name.
     */
    public static function toolResult(string $toolCallId, string $toolName, string $content): self
    {
        return new self(self::TOOL, $content, toolCallId: $toolCallId, toolName: $toolName);
    }
}
