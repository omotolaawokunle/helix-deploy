<?php

declare(strict_types=1);

namespace App\Modules\Databases\Exceptions;

use RuntimeException;

/**
 * The message is shown to users; it must never carry keys or signed URLs.
 */
final class BackupStorageException extends RuntimeException
{
}
