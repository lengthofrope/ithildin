<?php

namespace App\Enrichment\Exceptions;

/**
 * Thrown before sending when an external id is not in its source's format; the source cannot know it, so retrying will not help.
 */
class ExternalIdMalformed extends ExternalIdUnknown
{
}
