<?php

namespace App\Enrichment;

/**
 * Where one enrichment stands: waiting, being looked up, written, or why it was not.
 */
enum EnrichmentStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Done = 'done';
    case Failed = 'failed';
    case NotFound = 'not_found';
    case Skipped = 'skipped';
    case Removed = 'removed';
}
