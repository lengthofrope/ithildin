<?php

namespace App\Imports;

use RuntimeException;

/**
 * Thrown when a review decision, an approval or an undo does not fit the batch or its item.
 */
class ImportReviewRefused extends RuntimeException
{
}
