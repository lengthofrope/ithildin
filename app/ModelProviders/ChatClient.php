<?php

namespace App\ModelProviders;

use App\ModelProviders\Exceptions\ModelCallFailed;
use App\ModelProviders\Exceptions\ModelCapabilityMissing;
use App\Models\ProviderModel;

/**
 * Sends a conversation to the chat model the factory resolved for a role and realm.
 */
interface ChatClient
{
    /**
     * Send the messages and return the content of the reply, constrained to the JSON schema when one is given.
     *
     * @param  list<array{role: string, content: string}>  $messages
     * @param  array<string, mixed>|null  $format
     *
     * @throws ModelCallFailed
     */
    public function chat(array $messages, ?array $format = null): string;

    /**
     * Send the conversation with the tools the model may call and return its reply.
     *
     * @param  list<ChatMessage>  $messages
     * @param  list<ToolDefinition>  $tools
     *
     * @throws ModelCapabilityMissing when the model cannot call tools; no request is sent
     * @throws ModelCallFailed
     */
    public function chatWithTools(array $messages, array $tools): ToolChatReply;

    /**
     * Whether the model is flagged for tool calling and its driver speaks a tool-calling API.
     */
    public function supportsTools(): bool;

    /**
     * The model that answers.
     */
    public function model(): ProviderModel;
}
