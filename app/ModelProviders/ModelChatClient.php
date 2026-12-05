<?php

namespace App\ModelProviders;

use App\ModelProviders\Exceptions\ModelCapabilityMissing;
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
        private readonly ChatDriver $driver,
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
    public function chatWithTools(array $messages, array $tools): ToolChatReply
    {
        $driver = $this->driver;

        if (! $this->supportsTools() || ! $driver instanceof ToolChatDriver) {
            throw ModelCapabilityMissing::for($this->role, $this->model, ModelCapability::ToolCalling);
        }

        return $this->log->record(
            $this->realm,
            $this->role,
            $this->model,
            'chat_tools',
            fn () => $driver->chatWithTools($this->model, $messages, $tools),
        );
    }

    /**
     * {@inheritDoc}
     */
    public function supportsTools(): bool
    {
        return $this->model->hasCapability(ModelCapability::ToolCalling) && $this->driver instanceof ToolChatDriver;
    }

    /**
     * {@inheritDoc}
     */
    public function model(): ProviderModel
    {
        return $this->model;
    }
}
