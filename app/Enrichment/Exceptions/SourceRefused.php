<?php

namespace App\Enrichment\Exceptions;

/**
 * Thrown when the source refused the request (401 or 403), usually because of a wrong or expired key; retrying will not help.
 */
class SourceRefused extends SourceFailure
{
}
