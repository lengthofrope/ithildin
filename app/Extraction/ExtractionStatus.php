<?php

namespace App\Extraction;

/**
 * Where one extraction run of a note stands.
 */
enum ExtractionStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Proposed = 'proposed';
    case Failed = 'failed';
    case Reviewed = 'reviewed';
    case Superseded = 'superseded';
}
