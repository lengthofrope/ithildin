<?php

namespace App\ModelProviders;

use App\ModelProviders\Exceptions\ModelCallFailed;
use App\Models\ModelProvider;

/**
 * Speaks one kind of model API; the provider and model records say where and what to call. A driver also implements the role interfaces its API allows.
 */
interface ModelDriver
{
    /**
     * Check that the provider answers with the configured address and key.
     *
     * @throws ModelCallFailed
     */
    public function check(ModelProvider $provider): void;
}
