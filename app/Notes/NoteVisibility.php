<?php

namespace App\Notes;

/**
 * Who may see a note inside its realm.
 */
enum NoteVisibility: string
{
    case Shared = 'shared';
    case Private = 'private';
}
