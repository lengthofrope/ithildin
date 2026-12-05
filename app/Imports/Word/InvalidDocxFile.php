<?php

namespace App\Imports\Word;

use RuntimeException;

/**
 * A file that could not be read as a Word document, or that holds no text.
 */
class InvalidDocxFile extends RuntimeException
{
}
