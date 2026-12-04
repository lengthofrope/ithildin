<?php

namespace App\ModelProviders;

use App\Models\ProviderModel;

/**
 * The chat client the factory hands out: the resolved model's driver, bound to that model.
 */
final class ModelChatClient implements ChatClient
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
    public function chat(array $messages, ?array $format = null): string
    {
        return $this->driver->chat($this->model, $messages, $format);
    }

    /**
     * {@inheritDoc}
     */
    public function model(): ProviderModel
    {
        return $this->model;
    }
}
