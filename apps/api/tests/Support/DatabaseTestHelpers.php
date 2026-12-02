<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Credentials\Models\Credential;
use App\Modules\Databases\Contracts\BackupStorageInterface;
use App\Modules\Databases\DTOs\StorageKeys;
use App\Modules\Databases\Enums\DatabaseTaskStatus;
use App\Modules\Databases\Exceptions\BackupStorageException;
use App\Modules\Databases\Models\BackupDestination;
use App\Modules\Databases\Models\DatabaseBackup;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Servers\Models\Server;
use App\Modules\Teams\Enums\TeamRole;
use App\Packages\Connections\ServerConnectionManager;
use App\Packages\SSH\FakeSSHConnection;

final class FakeBackupStorage implements BackupStorageInterface
{
    /** @var list<string> */
    public array $deleted = [];

    public int $size = 2048;

    public ?string $error = null;

    public function verify(BackupDestination $destination, StorageKeys $keys): void
    {
        $this->failIfAsked();
    }

    public function uploadUrl(BackupDestination $destination, string $key, int $seconds): string
    {
        return 'https://s3.example.test/'.$key.'?X-Amz-Signature=sign3d';
    }

    public function downloadUrl(BackupDestination $destination, string $key, int $seconds): string
    {
        return $this->uploadUrl($destination, $key, $seconds);
    }

    public function size(BackupDestination $destination, string $key): int
    {
        $this->failIfAsked();

        return $this->size;
    }

    public function delete(BackupDestination $destination, string $key): void
    {
        $this->failIfAsked();
        $this->deleted[] = $key;
    }

    private function failIfAsked(): void
    {
        if ($this->error !== null) {
            throw new BackupStorageException($this->error);
        }
    }
}

/**
 * @return array{0: Organization, 1: Server, 2: User, 3: BackupDestination, 4: FakeBackupStorage}
 */
function databaseFixture(TeamRole $role = TeamRole::ADMIN): array
{
    [$organization, $server, , $deployment] = executionFixture();
    $user = User::query()->findOrFail($deployment->triggered_by);
    $organization->users()->attach($user->getKey(), ['role' => $role->value]);

    $credential = Credential::query()->create([
        'organization_id' => (string) $organization->getKey(),
        'type' => 'ssh_private_key',
        'name' => 'Server key',
        'encrypted_value' => 'ciphertext',
        'nonce' => 'nonce',
        'created_by' => (string) $user->getKey(),
    ]);
    $server->forceFill([
        'credential_id' => (string) $credential->getKey(),
        'installed_services' => ['postgresql' => ['installed' => true], 'mysql' => ['installed' => true]],
    ])->save();

    $storage = new FakeBackupStorage();
    app()->instance(BackupStorageInterface::class, $storage);

    return [$organization, $server, $user, backupDestination($organization), $storage];
}

function backupDestination(Organization $organization): BackupDestination
{
    return BackupDestination::query()->create([
        'organization_id' => (string) $organization->getKey(),
        'name' => 'Offsite',
        'endpoint' => 'https://s3.example.test',
        'region' => 'auto',
        'bucket' => 'backups',
        'prefix' => 'helix',
    ]);
}

/**
 * @param array<string, mixed> $overrides
 */
function databaseBackup(Server $server, BackupDestination $destination, array $overrides = []): DatabaseBackup
{
    $backup = DatabaseBackup::query()->make([
        'organization_id' => (string) $destination->organization_id,
        'server_id' => (string) $server->getKey(),
        'server_name' => $server->hostname,
        'backup_destination_id' => (string) $destination->getKey(),
        'engine' => 'postgresql',
        'database' => 'my_app',
        'status' => DatabaseTaskStatus::SUCCEEDED,
        'object_key' => 'helix/'.bin2hex(random_bytes(4)).'.dump',
        'size_bytes' => 2048,
        'database_size_bytes' => 4096,
        'checksum' => str_repeat('a', 64),
    ]);
    $backup->forceFill($overrides)->save();

    return $backup;
}

function fakeServerSsh(): FakeSSHConnection
{
    $ssh = fakeSsh();
    test()->mock(ServerConnectionManager::class)->shouldReceive('connect')->andReturn($ssh);

    return $ssh;
}
