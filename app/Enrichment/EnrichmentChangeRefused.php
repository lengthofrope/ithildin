<?php

namespace App\Enrichment;

use RuntimeException;

/**
 * Thrown when an enrichment cannot be removed or enriched again in its current status, such as while its job is running.
 */
class EnrichmentChangeRefused extends RuntimeException
{
}
