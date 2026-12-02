<?php

declare(strict_types=1);

namespace App\Modules\Databases\Contracts;

use App\Modules\Databases\DTOs\StorageKeys;
use App\Modules\Databases\Exceptions\BackupStorageException;
use App\Modules\Databases\Models\BackupDestination;

/**
 * Servers only ever receive signed URLs; the access keys stay in the control plane.
 */
interface BackupStorageInterface
{
    /**
     * Writes, reads and deletes a small object.
     *
     * @throws BackupStorageException
     */
    public function verify(BackupDestination $destination, StorageKeys $keys): void;

    public function uploadUrl(BackupDestination $destination, string $key, int $seconds): string;

    public function downloadUrl(BackupDestination $destination, string $key, int $seconds): string;

    /**
     * @throws BackupStorageException when the object is missing or unreadable.
     */
    public function size(BackupDestination $destination, string $key): int;

    /**
     * @throws BackupStorageException
     */
    public function delete(BackupDestination $destination, string $key): void;
}
