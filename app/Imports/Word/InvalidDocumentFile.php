<?php

namespace App\Imports\Word;

use RuntimeException;

/**
 * A file that could not be read as a document, or that holds no text.
 */
class InvalidDocumentFile extends RuntimeException
{
}
