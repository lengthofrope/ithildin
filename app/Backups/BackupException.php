<?php

namespace App\Backups;

use RuntimeException;

/**
 * Raised when a backup or restore cannot complete; the message says why.
 */
final class BackupException extends RuntimeException
{
}
