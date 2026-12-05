<?php

namespace App\Enrichment\Exceptions;

/**
 * Thrown when the source answered with something that is not a JSON object or list, or with an unexpected status; retrying will not help.
 */
class SourceResponseInvalid extends SourceFailure
{
}
