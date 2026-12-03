<?php

declare(strict_types=1);

namespace App\Modules\Servers\Jobs;

use App\Modules\Credentials\CredentialVault;
use App\Modules\Servers\Events\ServerDatabaseBrowseReady;
use App\Modules\Servers\Models\Server;
use App\Modules\Servers\Services\ServerDatabaseConnectionResolver;
use App\Packages\DatabaseBrowser\Contracts\ReadOnlyDatabaseClientInterface;
use App\Packages\DatabaseBrowser\DTOs\DatabaseRowQuery;
use App\Packages\DatabaseBrowser\Enums\DatabaseBrowseKind;
use App\Packages\DatabaseBrowser\Enums\DatabaseEngine;
use App\Packages\DatabaseBrowser\Support\BrowseFailure;
use App\Packages\DatabaseBrowser\Support\BrowsePayload;
use App\Packages\DatabaseBrowser\Support\BrowseRequestGate;
use App\Packages\SSH\SSHManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

final class BrowseServerDatabaseJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly string $serverId,
        public readonly string $organizationId,
        public readonly DatabaseEngine $engine,
        public readonly DatabaseBrowseKind $kind,
        public readonly ?string $database,
        public readonly ?string $table,
        public readonly ?DatabaseRowQuery $rowQuery,
    ) {
        $this->onQueue('commands');
    }

    public function handle(
        SSHManager $sshManager,
        CredentialVault $credentialVault,
        ServerDatabaseConnectionResolver $connectionResolver,
        ReadOnlyDatabaseClientInterface $databaseClient,
    ): void {
        $server = Server::query()
            ->withoutGlobalScope('owned_by_organization')
            ->whereKey($this->serverId)
            ->first();

        if ($server === null) {
            return;
        }

        $org = $server->organization;

        if ($org === null || (string) $org->getKey() !== $this->organizationId) {
            return;
        }

        $cacheKey = self::cacheKey(
            $this->serverId,
            $this->engine,
            $this->kind,
            $this->database,
            $this->table,
            $this->rowQuery,
        );

        try {
            $config = $connectionResolver->resolve($server, $org, $this->engine);
            $connection = $sshManager->connect($server, $credentialVault)->connect();

            try {
                $payload = match ($this->kind) {
                    DatabaseBrowseKind::DATABASES => [
                        'databases' => $databaseClient->listDatabases($connection, $config),
                    ],
                    DatabaseBrowseKind::TABLES => BrowsePayload::tables(
                        (string) $this->database,
                        $databaseClient->listTables($connection, $config, (string) $this->database),
                    ),
                    DatabaseBrowseKind::ROWS => BrowsePayload::rows(
                        (string) $this->database,
                        (string) $this->table,
                        $databaseClient->fetchRows(
                            $connection,
                            $config,
                            (string) $this->database,
                            (string) $this->table,
                            $this->rowQuery ?? new DatabaseRowQuery,
                        ),
                    ),
                };

                Cache::put($cacheKey, [
                    'status' => 'ready',
                    ...$payload,
                ], now()->addMinutes(5));

                event(new ServerDatabaseBrowseReady(
                    serverId: $this->serverId,
                    organizationId: $this->organizationId,
                    engine: $this->engine->value,
                    kind: $this->kind->value,
                    database: $this->database,
                    table: $this->table,
                    limit: $this->rowQuery?->limit ?? 50,
                    page: $this->rowQuery?->page,
                    filters: $this->serializeFilters(),
                    status: 'ready',
                ));
            } finally {
                $connection->disconnect();
            }
        } catch (\Throwable $th) {
            $message = BrowseFailure::message($th, 'Unable to browse database.');

            Cache::put($cacheKey, [
                'status' => 'failed',
                'message' => $message,
            ], now()->addMinutes(1));

            event(new ServerDatabaseBrowseReady(
                serverId: $this->serverId,
                organizationId: $this->organizationId,
                engine: $this->engine->value,
                kind: $this->kind->value,
                database: $this->database,
                table: $this->table,
                limit: $this->rowQuery?->limit ?? 50,
                page: $this->rowQuery?->page,
                filters: $this->serializeFilters(),
                status: 'failed',
                message: $message,
            ));
        } finally {
            BrowseRequestGate::leave($cacheKey);
        }
    }

    public static function cacheKey(
        string $serverId,
        DatabaseEngine $engine,
        DatabaseBrowseKind $kind,
        ?string $database,
        ?string $table,
        ?DatabaseRowQuery $rowQuery,
    ): string {
        return implode(':', array_filter([
            'server_db',
            $serverId,
            $engine->value,
            $kind->value,
            $database,
            $table,
            $kind === DatabaseBrowseKind::ROWS ? $rowQuery?->fingerprint() : null,
        ], static fn (?string $part): bool => $part !== null && $part !== ''));
    }

    /**
     * @return list<array{column: string, operator: string, value: string|null}>
     */
    private function serializeFilters(): array
    {
        return $this->rowQuery?->filtersToArray() ?? [];
    }
}
