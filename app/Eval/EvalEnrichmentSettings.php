<?php

namespace App\Eval;

use App\Enrichment\EnrichmentSettings;
use App\Enrichment\EnrichmentSource;

/**
 * Settings under which the eval loads its fixtures: the global switch reads as off, so no write queues a live enrichment job, and every source counts as active, because the eval reads each from its recordings and sends nothing.
 */
class EvalEnrichmentSettings extends EnrichmentSettings
{
    /**
     * Writes during the eval load never queue a live enrichment job, whatever the global switch says.
     */
    public function isEnabled(): bool
    {
        return false;
    }

    /**
     * The eval reads every source from its recordings.
     */
    public function isActive(EnrichmentSource $source): bool
    {
        return true;
    }
}
