<?php

namespace App\Imports;

/**
 * What became of one imported row.
 */
enum ImportRowStatus: string
{
    case Pending = 'pending';
    case Proposed = 'proposed';
    case Duplicate = 'duplicate';
    case Skipped = 'skipped';
    case Written = 'written';
    case Undone = 'undone';
}
