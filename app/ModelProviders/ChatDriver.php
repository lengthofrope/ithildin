<?php

namespace App\ModelProviders;

use App\ModelProviders\Exceptions\ModelCallFailed;
use App\Models\ProviderModel;

/**
 * A driver whose API can answer a conversation, optionally constrained to a JSON schema.
 */
interface ChatDriver extends ModelDriver
{
    /**
     * Send the messages to the model and return the content of its reply, constrained to the JSON schema when one is given.
     *
     * @param  list<array{role: string, content: string}>  $messages
     * @param  array<string, mixed>|null  $format
     *
     * @throws ModelCallFailed
     */
    public function chat(ProviderModel $model, array $messages, ?array $format = null): string;
}
