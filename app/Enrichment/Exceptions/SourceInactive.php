<?php

namespace App\Enrichment\Exceptions;

/**
 * Thrown when a lookup may not leave the machine: enrichment or the source is switched off or lacks its key, or the gateway serves only from the cache and the answer is not in it.
 */
class SourceInactive extends SourceFailure
{
}
