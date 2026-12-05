<?php

namespace App\Enrichment\Exceptions;

/**
 * Thrown when the source timed out, could not be reached or answered with a server error; worth retrying later.
 */
class SourceUnavailable extends SourceFailure
{
}
