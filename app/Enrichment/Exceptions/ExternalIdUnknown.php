<?php

namespace App\Enrichment\Exceptions;

/**
 * Thrown when the source does not know the external id (404); retrying will not help.
 */
class ExternalIdUnknown extends SourceFailure
{
}
