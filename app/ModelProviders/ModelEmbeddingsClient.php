<?php

namespace App\ModelProviders;

use App\Models\ProviderModel;

/**
 * The embeddings client the factory hands out: the resolved model's driver, bound to that model.
 */
final class ModelEmbeddingsClient implements EmbeddingsClient
{
    /**
     * Bind the driver to the model.
     */
    public function __construct(private readonly ModelDriver $driver, private readonly ProviderModel $model)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function embedDocuments(array $texts): array
    {
        return $this->driver->embed($this->model, $texts, EmbeddingPurpose::Document);
    }

    /**
     * {@inheritDoc}
     */
    public function embedQuery(string $text): array
    {
        return $this->driver->embed($this->model, [$text], EmbeddingPurpose::Query)[0];
    }

    /**
     * {@inheritDoc}
     */
    public function model(): ProviderModel
    {
        return $this->model;
    }
}
