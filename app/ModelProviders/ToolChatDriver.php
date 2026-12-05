<?php

namespace App\ModelProviders;

use App\ModelProviders\Exceptions\ModelCallFailed;
use App\Models\ProviderModel;

/**
 * A driver whose API lets the model call tools; it maps the vendor-neutral messages, tools and calls to its API and back.
 */
interface ToolChatDriver extends ModelDriver
{
    /**
     * Send the conversation with the tools the model may call and return its reply: content, tool calls or both.
     *
     * @param  list<ChatMessage>  $messages
     * @param  list<ToolDefinition>  $tools
     *
     * @throws ModelCallFailed
     */
    public function chatWithTools(ProviderModel $model, array $messages, array $tools): ToolChatReply;
}
