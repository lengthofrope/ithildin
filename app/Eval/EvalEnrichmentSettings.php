<?php

namespace App\Eval;

use App\Enrichment\EnrichmentSettings;
use App\Enrichment\EnrichmentSource;

/**
 * Settings under which the eval enriches from recorded answers: every source counts as active, because nothing is sent and no key is needed.
 */
class EvalEnrichmentSettings extends EnrichmentSettings
{
    /**
     * The eval enriches whatever the global switch says.
     */
    public function isEnabled(): bool
    {
        return true;
    }

    /**
     * The eval reads every source from its recordings.
     */
    public function isActive(EnrichmentSource $source): bool
    {
        return true;
    }
}
