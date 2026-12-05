<?php

namespace App\Graph;

/**
 * What a member's correction of a fact about themselves asks for: the fact ended, or the fact replaced by one with another end.
 */
enum CorrectionKind: string
{
    case End = 'end';
    case Replace = 'replace';
}
