<?php

namespace App\Notes;

/**
 * Where a note stands on its way into the searchable graph.
 */
enum EmbeddingStatus: string
{
    case Pending = 'pending';
    case Embedded = 'embedded';
    case Failed = 'failed';
}
