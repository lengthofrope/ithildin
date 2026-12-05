<?php

namespace App\Extraction;

/**
 * What one proposed item of an extraction is: a node, an edge, or the closure of an existing edge that a correction asks for.
 */
enum ExtractionItemKind: string
{
    case Node = 'node';
    case Edge = 'edge';
    case Closure = 'closure';
}
