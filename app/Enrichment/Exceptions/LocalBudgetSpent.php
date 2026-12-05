<?php

namespace App\Enrichment\Exceptions;

/**
 * Thrown when the local budget of the source is spent; nothing was sent, so waiting the given seconds is not a failed attempt.
 */
class LocalBudgetSpent extends SourceRateLimited
{
}
