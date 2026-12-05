<?php

namespace App\Imports;

use RuntimeException;

/**
 * Thrown when an import mapping is malformed or inconsistent.
 */
class InvalidImportMapping extends RuntimeException
{
}
