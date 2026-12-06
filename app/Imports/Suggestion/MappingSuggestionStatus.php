<?php

namespace App\Imports\Suggestion;

/**
 * Where the mapping suggestion of an import batch stands.
 */
enum MappingSuggestionStatus: string
{
    case Recognised = 'recognised';
    case Queued = 'queued';
    case Running = 'running';
    case Done = 'done';
    case Failed = 'failed';
}
