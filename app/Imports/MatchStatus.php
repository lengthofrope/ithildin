<?php

namespace App\Imports;

/**
 * How a proposed entity relates to the nodes already in the realm.
 */
enum MatchStatus: string
{
    case New = 'new';
    case Matched = 'matched';
    case Conflict = 'conflict';
}
