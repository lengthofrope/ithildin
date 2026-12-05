<?php

namespace App\Enrichment\Exceptions;

use RuntimeException;

/**
 * Base of every reason a lookup at an enrichment source gave no usable answer.
 */
abstract class SourceFailure extends RuntimeException
{
}
