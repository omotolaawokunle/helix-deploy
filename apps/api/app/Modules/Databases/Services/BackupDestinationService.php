<?php

declare(strict_types=1);

namespace App\Modules\Databases\Services;

use App\Models\User;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Credentials\CredentialVault;
use App\Modules\Databases\Contracts\BackupStorageInterface;
use App\Modules\Databases\DTOs\StorageKeys;
use App\Modules\Databases\Enums\DatabaseTaskStatus;
use App\Modules\Databases\Exceptions\BackupStorageException;
use App\Modules\Databases\Models\BackupDestination;
use App\Modules\Databases\Models\DatabaseBackup;
use App\Modules\Databases\Models\DatabaseBackupSchedule;
use App\Modules\Organizations\Models\Organization;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class BackupDestinationService
{
    public function __construct(
        private readonly BackupStorageInterface $storage,
        private readonly CredentialVault $credentialVault,
    ) {
    }

    /**
     * @param array{name: string, endpoint: ?string, region: string, bucket: string, prefix: string} $attributes
     */
    public function create(Organization $organization, User $actor, array $attributes, StorageKeys $keys): BackupDestination
    {
        $destination = new BackupDestination([
            ...$attributes,
            'organization_id' => (string) $organization->getKey(),
            'created_by' => (string) $actor->getKey(),
        ]);
        $destination->id = (string) Str::uuid();
        $this->verify($destination, $keys);

        DB::transaction(function () use ($organization, $destination, $keys): void {
            $destination->save();
            $this->storeKeys($organization, $destination, $keys);
            AuditLog::record(
                operation: 'backup_destination.created',
                resource: $destination,
                afterState: $this->auditState($destination),
            );
        });

        return $destination;
    }

    /**
     * The bucket cannot change: existing backups are found through it.
     */
    public function update(BackupDestination $destination, string $name, ?StorageKeys $keys): BackupDestination
    {
        if ($keys !== null) {
            $this->verify($destination, $keys);
        }

        DB::transaction(function () use ($destination, $name, $keys): void {
            $before = $this->auditState($destination);
            $destination->fill(['name' => $name])->save();

            if ($keys !== null) {
                $this->storeKeys($destination->organization, $destination, $keys);
            }

            AuditLog::record(
                operation: 'backup_destination.updated',
                resource: $destination,
                beforeState: $before,
                afterState: [...$this->auditState($destination), 'keysChanged' => $keys !== null],
            );
        });

        return $destination;
    }

    /**
     * Forgets the destination and its backups. The files stay in the bucket.
     */
    public function delete(BackupDestination $destination): void
    {
        $backups = DatabaseBackup::query()
            ->withoutGlobalScope('owned_by_organization')
            ->where('backup_destination_id', $destination->getKey());

        $inUse = DatabaseBackupSchedule::query()
            ->withoutGlobalScope('owned_by_organization')
            ->where('backup_destination_id', $destination->getKey())
            ->exists()
            || (clone $backups)->whereIn('status', DatabaseTaskStatus::active())->exists();

        abort_if($inUse, 409, 'A backup schedule or a running backup uses this storage. Remove or wait for it first.');

        DB::transaction(function () use ($destination, $backups): void {
            AuditLog::record(
                operation: 'backup_destination.deleted',
                resource: $destination,
                beforeState: [...$this->auditState($destination), 'backupsForgotten' => (clone $backups)->count()],
            );
            $backups->delete();
            $this->credentialVault->deleteCloudProviderCredential($destination->organization, $destination->credentialName());
            $destination->delete();
        });
    }

    private function verify(BackupDestination $destination, StorageKeys $keys): void
    {
        try {
            $this->storage->verify($destination, $keys);
        } catch (BackupStorageException $exception) {
            throw ValidationException::withMessages(['bucket' => [$exception->getMessage()]]);
        }
    }

    private function storeKeys(Organization $organization, BackupDestination $destination, StorageKeys $keys): void
    {
        $this->credentialVault->storeCloudProviderCredential(
            $organization,
            $destination->credentialName(),
            json_encode([
                'accessKeyId' => $keys->accessKeyId,
                'secretAccessKey' => $keys->secretAccessKey,
            ], JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function auditState(BackupDestination $destination): array
    {
        return $destination->only(['name', 'endpoint', 'region', 'bucket', 'prefix']);
    }
}
