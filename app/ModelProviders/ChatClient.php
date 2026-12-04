<?php

namespace App\ModelProviders;

use App\ModelProviders\Exceptions\ModelCallFailed;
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
     * The model that answers.
     */
    public function model(): ProviderModel;
}
