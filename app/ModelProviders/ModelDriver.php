<?php

namespace App\ModelProviders;

use App\ModelProviders\Exceptions\ModelCallFailed;
use App\Models\ProviderModel;

/**
 * Speaks one kind of model API; the provider and model records say where and what to call.
 */
interface ModelDriver
{
    /**
     * Embed the inputs with the model, applying its prefix for the purpose, and return one vector per input.
     *
     * @param  list<string>  $inputs
     * @return list<list<float>>
     *
     * @throws ModelCallFailed
     */
    public function embed(ProviderModel $model, array $inputs, EmbeddingPurpose $purpose): array;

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
