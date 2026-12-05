<?php

namespace App\Imports;

/**
 * Where an import batch stands between upload and undo.
 */
enum ImportBatchStatus: string
{
    case Uploaded = 'uploaded';
    case Proposing = 'proposing';
    case Review = 'review';
    case Writing = 'writing';
    case Done = 'done';
    case Failed = 'failed';
    case Undone = 'undone';
}
