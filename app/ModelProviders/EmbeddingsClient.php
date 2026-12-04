<?php

namespace App\ModelProviders;

use App\ModelProviders\Exceptions\ModelCallFailed;
use App\Models\ProviderModel;

/**
 * Turns texts into vectors with the model the factory resolved for a realm.
 */
interface EmbeddingsClient
{
    /**
     * Embed texts that will be stored and searched, one vector per text.
     *
     * @param  list<string>  $texts
     * @return list<list<float>>
     *
     * @throws ModelCallFailed
     */
    public function embedDocuments(array $texts): array;

    /**
     * Embed a question to search the stored texts with.
     *
     * @return list<float>
     *
     * @throws ModelCallFailed
     */
    public function embedQuery(string $text): array;

    /**
     * The model that produces the vectors.
     */
    public function model(): ProviderModel;
}
