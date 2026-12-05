<?php

namespace App\ModelProviders;

use App\ModelProviders\Exceptions\ModelCallFailed;
use App\Models\ProviderModel;

/**
 * A driver whose API can embed text.
 */
interface EmbeddingsDriver extends ModelDriver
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
}
