<?php

namespace App\Extraction;

/**
 * What became of one proposed node or edge of an extraction.
 */
enum ExtractionItemStatus: string
{
    case Proposed = 'proposed';
    case WaitingType = 'waiting_type';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Dropped = 'dropped';
}
