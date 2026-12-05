<?php

namespace App\Graph;

/**
 * What a graph amendment changes in the graph.
 */
enum GraphAmendmentKind: string
{
    case Close = 'close';

    case Alias = 'alias';

    case SameAs = 'same_as';

    case Unlink = 'unlink';

    case Hide = 'hide';

    case Unhide = 'unhide';
}
