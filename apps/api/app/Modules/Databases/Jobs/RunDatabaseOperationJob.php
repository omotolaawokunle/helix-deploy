<?php

declare(strict_types=1);

namespace App\Modules\Databases\Jobs;

use App\Modules\Credentials\CredentialVault;
use App\Modules\Databases\Concerns\ActsForRequester;
use App\Modules\Databases\Contracts\BackupStorageInterface;
use App\Modules\Databases\Enums\DatabaseOperationType;
use App\Modules\Databases\Models\BackupDestination;
use App\Modules\Databases\Models\DatabaseBackup;
use App\Modules\Databases\Models\DatabaseOperation;
use App\Modules\Databases\Models\DatabaseUser;
use App\Modules\Databases\Services\DatabaseScriptRunner;
use App\Modules\Databases\Services\DatabaseTaskService;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Servers\Jobs\BrowseServerDatabaseJob;
use App\Modules\Servers\Models\Server;
use App\Packages\DatabaseAdmin\DatabaseScripts;
use App\Packages\DatabaseBrowser\Enums\DatabaseBrowseKind;
use App\Packages\DatabaseBrowser\Enums\DatabaseEngine;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class RunDatabaseOperationJob implements ShouldQueue
{
    use ActsForRequester;
    use Queueable;

    private const QUICK_SECONDS = 600;

    public int $timeout;

    public int $tries = 1;

    public function __construct(
        public readonly string $operationId,
    ) {
        $this->timeout = RunDatabaseBackupJob::minutes() * 60 + 300;
    }

    public function handle(
        DatabaseTaskService $tasks,
        DatabaseScriptRunner $runner,
        BackupStorageInterface $storage,
        CredentialVault $vault,
    ): void {
        $operation = $this->operation();

        if ($operation === null || ! $tasks->start($operation)) {
            return;
        }

        $this->actFor($operation->triggered_by);

        $server = Server::query()->withoutGlobalScope('owned_by_organization')->findOrFail($operation->server_id);
        $organization = Organization::query()->findOrFail($operation->organization_id);
        $createsUser = $operation->username !== null && $operation->type !== DatabaseOperationType::DROP_USER;
        $password = $createsUser ? Str::random(32) : null;
        $user = null;

        try {
            // Stored first: a login whose password nobody has is worse than an unused secret.
            $user = $password !== null ? $this->storeUser($operation, $server, $organization, $vault, $password) : null;
            [$script, $seconds, $secrets] = $this->script($operation, $password, $storage);

            $runner->run($server, $script, $seconds, $secrets);

            if ($operation->type === DatabaseOperationType::DROP_USER) {
                $this->forgetUser($this->findUser($operation), $organization, $vault);
            }

            $tasks->succeed($operation);
        } catch (Throwable $exception) {
            $this->forgetUser($user, $organization, $vault);
            $tasks->fail($operation, $this->explain($operation, $exception));
        } finally {
            Cache::forget(BrowseServerDatabaseJob::cacheKey(
                (string) $server->getKey(),
                $operation->engine,
                DatabaseBrowseKind::DATABASES,
                null,
                null,
                null,
            ));
        }
    }

    public function failed(Throwable $exception): void
    {
        $operation = $this->operation();

        if ($operation !== null) {
            app(DatabaseTaskService::class)->fail(
                $operation,
                $this->explain($operation, new RuntimeException('The job stopped unexpectedly.')),
            );
        }
    }

    /**
     * @return array{0: string, 1: int, 2: list<string>} Script, time limit, secrets in it.
     */
    private function script(DatabaseOperation $operation, ?string $password, BackupStorageInterface $storage): array
    {
        $engine = $operation->engine;
        $database = (string) $operation->database;
        $username = $operation->username;

        if (! $operation->type->isRestore()) {
            return [match ($operation->type) {
                DatabaseOperationType::CREATE_DATABASE => DatabaseScripts::createDatabase($engine, $database, $username, $password),
                DatabaseOperationType::DROP_DATABASE => DatabaseScripts::dropDatabase($engine, $database),
                DatabaseOperationType::CREATE_USER => DatabaseScripts::createUser($engine, (string) $username, (string) $password, $database),
                DatabaseOperationType::DROP_USER => DatabaseScripts::dropUser($engine, (string) $username),
            }, self::QUICK_SECONDS, [(string) $password]];
        }

        $backup = DatabaseBackup::query()->withoutGlobalScope('owned_by_organization')->find($operation->database_backup_id)
            ?? throw new RuntimeException('The backup no longer exists. Nothing was changed.');
        $destination = BackupDestination::query()->withoutGlobalScope('owned_by_organization')
            ->findOrFail($backup->backup_destination_id);
        $seconds = RunDatabaseBackupJob::minutes() * 60;
        $url = $storage->downloadUrl($destination, $backup->object_key, $seconds);
        $file = [$url, (string) $backup->checksum, (int) $backup->size_bytes, (int) $backup->database_size_bytes];

        return [
            $operation->type === DatabaseOperationType::RESTORE_NEW
                ? DatabaseScripts::restoreAsNew($engine, $database, $username, $password, ...$file)
                : DatabaseScripts::restoreOver($engine, $database, (string) $operation->kept_as, ...$file),
            $seconds,
            [$url, (string) $password],
        ];
    }

    private function storeUser(
        DatabaseOperation $operation,
        Server $server,
        Organization $organization,
        CredentialVault $vault,
        string $password,
    ): DatabaseUser {
        if ($this->findUser($operation) !== null) {
            throw new RuntimeException("The user {$operation->username} already exists.");
        }

        $credential = $vault->storeServerSecret(
            $organization,
            $server,
            "{$server->hostname}-{$operation->engine->value}-user-{$operation->username}",
            $password,
        );

        return DatabaseUser::query()->create([
            'organization_id' => (string) $operation->organization_id,
            'server_id' => (string) $operation->server_id,
            'credential_id' => (string) $credential->getKey(),
            'engine' => $operation->engine,
            'username' => $operation->username,
            'database' => $operation->database,
        ]);
    }

    private function findUser(DatabaseOperation $operation): ?DatabaseUser
    {
        return DatabaseUser::query()
            ->withoutGlobalScope('owned_by_organization')
            ->where('server_id', $operation->server_id)
            ->where('engine', $operation->engine->value)
            ->where('username', $operation->username)
            ->first();
    }

    private function forgetUser(?DatabaseUser $user, Organization $organization, CredentialVault $vault): void
    {
        if ($user === null) {
            return;
        }

        $credentialId = $user->credential_id;
        $user->delete();

        if ($credentialId !== null) {
            $vault->delete((string) $credentialId, $organization);
        }
    }

    /**
     * A MySQL restore that is cut off can leave the database half imported.
     */
    private function explain(DatabaseOperation $operation, Throwable $exception): string
    {
        $message = $exception->getMessage();

        if ($operation->type === DatabaseOperationType::RESTORE_OVER
            && $operation->engine === DatabaseEngine::MYSQL
            && ! str_contains($message, (string) $operation->kept_as)
            && ! str_contains($message, 'not changed')
            && ! str_contains($message, 'Nothing was changed')) {
            $message .= " If {$operation->database} is incomplete, look for its previous data in {$operation->kept_as}.";
        }

        return $message;
    }

    private function operation(): ?DatabaseOperation
    {
        return DatabaseOperation::query()->withoutGlobalScope('owned_by_organization')->find($this->operationId);
    }
}
