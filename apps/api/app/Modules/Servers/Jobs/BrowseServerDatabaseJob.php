<?php

declare(strict_types=1);

namespace App\Modules\Servers\Jobs;

use App\Modules\Credentials\RoutineCredentialUse;
use App\Modules\Servers\Events\ServerDatabaseBrowseReady;
use App\Modules\Servers\Models\Server;
use App\Modules\Servers\Services\ServerDatabaseConnectionResolver;
use App\Modules\Shared\Support\FetchGate;
use App\Packages\Connections\ServerConnectionManager;
use App\Packages\DatabaseBrowser\Contracts\ReadOnlyDatabaseClientInterface;
use App\Packages\DatabaseBrowser\DTOs\DatabaseRowQuery;
use App\Packages\DatabaseBrowser\Enums\DatabaseBrowseKind;
use App\Packages\DatabaseBrowser\Enums\DatabaseEngine;
use App\Packages\DatabaseBrowser\Support\BrowseFailure;
use App\Packages\DatabaseBrowser\Support\BrowsePayload;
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
        ServerConnectionManager $connections,
        ServerDatabaseConnectionResolver $connectionResolver,
        ReadOnlyDatabaseClientInterface $databaseClient,
    ): void {
        // The controller recorded who asked for this.
        RoutineCredentialUse::during(fn () => $this->fetch($connections, $connectionResolver, $databaseClient));
    }

    private function fetch(
        ServerConnectionManager $connections,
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
            $connection = $connections->connect($server)->connect();

            try {
                $rowQuery = $this->rowQuery ?? new DatabaseRowQuery;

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
                        $databaseClient->fetchRows($connection, $config, (string) $this->database, (string) $this->table, $rowQuery),
                    ),
                    DatabaseBrowseKind::COUNT => [
                        'count' => $databaseClient->countRows($connection, $config, (string) $this->database, (string) $this->table, $rowQuery),
                    ],
                    DatabaseBrowseKind::VALUE => $databaseClient->fetchValue($connection, $config, (string) $this->database, (string) $this->table, $rowQuery),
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
            FetchGate::leave($cacheKey);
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
        // Hashed, because names can hold the separator.
        return implode(':', [
            'server_db',
            $serverId,
            $engine->value,
            $kind->value,
            hash('xxh128', json_encode([$database, $table, $rowQuery?->fingerprint()], JSON_THROW_ON_ERROR)),
        ]);
    }

    /**
     * @return list<array{column: string, operator: string, value: string|null}>
     */
    private function serializeFilters(): array
    {
        return $this->rowQuery?->filtersToArray() ?? [];
    }
}
