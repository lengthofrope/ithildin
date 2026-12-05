<?php

namespace App\ModelProviders;

use App\Models\ProviderModel;

/**
 * The outcome of a provider test: whether it passed, what to show the admin, the model that was tried and how long it took.
 */
final readonly class ProviderTestResult
{
    /**
     * Create the result.
     */
    public function __construct(
        public bool $succeeded,
        public string $message,
        public ?ProviderModel $model,
        public int $durationMs,
    ) {
    }
}
