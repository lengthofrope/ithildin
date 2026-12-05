<?php

namespace App\Graph;

use RuntimeException;

/**
 * Thrown when a graph write breaks a rule of the write path, such as a missing source reference or an edge across realms.
 */
class GraphWriteRefused extends RuntimeException
{
}
