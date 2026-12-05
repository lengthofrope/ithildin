<?php

namespace App\ModelProviders\Exceptions;

use App\Models\ProviderModel;
use App\Models\Realm;
use RuntimeException;

/**
 * An embedding switch was not started or retried; nothing was queued and the realm keeps its model.
 */
class EmbeddingSwitchRefused extends RuntimeException
{
    /**
     * The chosen model cannot make embeddings.
     */
    public static function noEmbeddings(ProviderModel $model): self
    {
        return new self("Model \"{$model->name}\" cannot make embeddings.");
    }

    /**
     * The chosen model's provider is disabled.
     */
    public static function disabled(ProviderModel $model): self
    {
        return new self("Model \"{$model->name}\" is on a disabled provider; enable \"{$model->provider->name}\" first.");
    }

    /**
     * The realm already searches with the chosen model.
     */
    public static function alreadyCurrent(Realm $realm, ProviderModel $model): self
    {
        return new self("Realm \"{$realm->name}\" already uses \"{$model->name}\" for embeddings.");
    }

    /**
     * The realm only allows local models and the chosen model's provider is not local.
     */
    public static function external(Realm $realm, ProviderModel $model): self
    {
        return new self("Realm \"{$realm->name}\" only allows local models, but \"{$model->name}\" sends data to {$model->provider->data_location->value}.");
    }

    /**
     * The realm has a queued or running switch.
     */
    public static function alreadySwitching(Realm $realm): self
    {
        return new self("Realm \"{$realm->name}\" is already switching embeddings models; wait until that switch is done or has failed.");
    }

    /**
     * Only a failed switch can be queued again.
     */
    public static function notFailed(): self
    {
        return new self('Only a failed switch can be retried.');
    }

    /**
     * A newer switch of the realm replaced the one to retry.
     */
    public static function superseded(Realm $realm): self
    {
        return new self("A newer switch for realm \"{$realm->name}\" replaced this one; start a new switch instead.");
    }
}
