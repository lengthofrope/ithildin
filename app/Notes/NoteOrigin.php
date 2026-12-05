<?php

namespace App\Notes;

/**
 * How a note entered the system.
 */
enum NoteOrigin: string
{
    case Capture = 'capture';
    case Manual = 'manual';
    case Import = 'import';
    case Correction = 'correction';
}
