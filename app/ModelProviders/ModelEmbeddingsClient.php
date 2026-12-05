<?php

namespace App\ModelProviders;

use App\Models\ProviderModel;
use App\Models\Realm;

/**
 * The embeddings client the factory hands out: the resolved model's driver, bound to that model and logging every call for the realm.
 */
final class ModelEmbeddingsClient implements EmbeddingsClient
{
    /**
     * Bind the driver to the model, the realm and the call log.
     */
    public function __construct(
        private readonly EmbeddingsDriver $driver,
        private readonly ProviderModel $model,
        private readonly Realm $realm,
        private readonly ModelCallLog $log,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function embedDocuments(array $texts): array
    {
        return $this->embed($texts, EmbeddingPurpose::Document);
    }

    /**
     * {@inheritDoc}
     */
    public function embedQuery(string $text): array
    {
        return $this->embed([$text], EmbeddingPurpose::Query)[0];
    }

    /**
     * {@inheritDoc}
     */
    public function model(): ProviderModel
    {
        return $this->model;
    }

    /**
     * Embed the texts through the driver as one logged call; an empty list needs no call.
     *
     * @param  list<string>  $texts
     * @return list<list<float>>
     */
    private function embed(array $texts, EmbeddingPurpose $purpose): array
    {
        if ($texts === []) {
            return [];
        }

        return $this->log->record(
            $this->realm,
            ModelRole::Embeddings,
            $this->model,
            'embed',
            fn () => $this->driver->embed($this->model, $texts, $purpose),
        );
    }
}
