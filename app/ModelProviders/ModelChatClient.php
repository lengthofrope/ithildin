<?php

namespace App\ModelProviders;

use App\Models\ProviderModel;
use App\Models\Realm;

/**
 * The chat client the factory hands out: the resolved model's driver, bound to that model and logging every call for the role and realm.
 */
final class ModelChatClient implements ChatClient
{
    /**
     * Bind the driver to the model, the role, the realm and the call log.
     */
    public function __construct(
        private readonly ModelDriver $driver,
        private readonly ProviderModel $model,
        private readonly ModelRole $role,
        private readonly Realm $realm,
        private readonly ModelCallLog $log,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function chat(array $messages, ?array $format = null): string
    {
        return $this->log->record(
            $this->realm,
            $this->role,
            $this->model,
            'chat',
            fn () => $this->driver->chat($this->model, $messages, $format),
        );
    }

    /**
     * {@inheritDoc}
     */
    public function model(): ProviderModel
    {
        return $this->model;
    }
}
