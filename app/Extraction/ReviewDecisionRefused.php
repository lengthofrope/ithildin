<?php

namespace App\Extraction;

use RuntimeException;

/**
 * Thrown when a review decision does not fit the item: it was already decided, an endpoint is still open, or an edit leaves the ontology.
 */
class ReviewDecisionRefused extends RuntimeException
{
}
