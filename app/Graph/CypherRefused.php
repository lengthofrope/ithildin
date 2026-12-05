<?php

namespace App\Graph;

use RuntimeException;

/**
 * Raised when the read-only console cannot run a query: a write, or invalid Cypher.
 */
final class CypherRefused extends RuntimeException
{
}
