<?php

declare(strict_types=1);

namespace App\Modules\Sites\Jobs;

use App\Modules\Credentials\RoutineCredentialUse;
use App\Modules\Shared\Support\FetchGate;
use App\Modules\Sites\Events\SiteDatabaseBrowseReady;
use App\Modules\Sites\Models\Site;
use App\Modules\Sites\Services\SiteDatabaseConnectionResolver;
use App\Packages\Connections\ServerConnectionManager;
use App\Packages\DatabaseBrowser\Contracts\ReadOnlyDatabaseClientInterface;
use App\Packages\DatabaseBrowser\DTOs\DatabaseRowQuery;
use App\Packages\DatabaseBrowser\Enums\DatabaseBrowseKind;
use App\Packages\DatabaseBrowser\Support\BrowseFailure;
use App\Packages\DatabaseBrowser\Support\BrowsePayload;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

final class BrowseSiteDatabaseJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly string $siteId,
        public readonly string $organizationId,
        public readonly DatabaseBrowseKind $kind,
        public readonly ?string $table,
        public readonly ?DatabaseRowQuery $rowQuery,
    ) {
        $this->onQueue('commands');
    }

    public function handle(
        ServerConnectionManager $connections,
        SiteDatabaseConnectionResolver $connectionResolver,
        ReadOnlyDatabaseClientInterface $databaseClient,
    ): void {
        // The controller recorded who asked for this.
        RoutineCredentialUse::during(fn () => $this->fetch($connections, $connectionResolver, $databaseClient));
    }

    private function fetch(
        ServerConnectionManager $connections,
        SiteDatabaseConnectionResolver $connectionResolver,
        ReadOnlyDatabaseClientInterface $databaseClient,
    ): void {
        $site = Site::query()
            ->withoutGlobalScope('owned_by_organization')
            ->whereKey($this->siteId)
            ->first();

        if ($site === null) {
            return;
        }

        $org = $site->organization;

        if ($org === null || (string) $org->getKey() !== $this->organizationId) {
            return;
        }

        $server = $site->server;

        if ($server === null) {
            return;
        }

        $cacheKey = self::cacheKey($this->siteId, $this->kind, $this->table, $this->rowQuery);

        try {
            $config = $connectionResolver->resolve($site, $org);
            $connection = $connections->connect($server)->connect();

            try {
                $database = (string) $config->database;
                $rowQuery = $this->rowQuery ?? new DatabaseRowQuery;

                $payload = match ($this->kind) {
                    DatabaseBrowseKind::TABLES => BrowsePayload::tables(
                        $database,
                        $databaseClient->listTables($connection, $config, $database),
                    ),
                    DatabaseBrowseKind::ROWS => BrowsePayload::rows(
                        $database,
                        (string) $this->table,
                        $databaseClient->fetchRows($connection, $config, $database, (string) $this->table, $rowQuery),
                    ),
                    DatabaseBrowseKind::COUNT => [
                        'count' => $databaseClient->countRows($connection, $config, $database, (string) $this->table, $rowQuery),
                    ],
                    DatabaseBrowseKind::VALUE => $databaseClient->fetchValue($connection, $config, $database, (string) $this->table, $rowQuery),
                    DatabaseBrowseKind::DATABASES => throw new \InvalidArgumentException('Site browse does not list databases.'),
                };

                Cache::put($cacheKey, [
                    'status' => 'ready',
                    'engine' => $config->engine->value,
                    ...$payload,
                ], now()->addMinutes(5));

                event(new SiteDatabaseBrowseReady(
                    serverId: (string) $server->getKey(),
                    organizationId: $this->organizationId,
                    siteId: $this->siteId,
                    kind: $this->kind->value,
                    table: $this->table,
                    page: $this->rowQuery?->page,
                    limit: $this->rowQuery?->limit ?? 50,
                    filters: $this->serializeFilters(),
                    status: 'ready',
                ));
            } finally {
                $connection->disconnect();
            }
        } catch (\Throwable $th) {
            $message = BrowseFailure::message($th, 'Unable to browse site database.');

            Cache::put($cacheKey, [
                'status' => 'failed',
                'message' => $message,
            ], now()->addMinutes(1));

            event(new SiteDatabaseBrowseReady(
                serverId: (string) $server->getKey(),
                organizationId: $this->organizationId,
                siteId: $this->siteId,
                kind: $this->kind->value,
                table: $this->table,
                page: $this->rowQuery?->page,
                limit: $this->rowQuery?->limit ?? 50,
                filters: $this->serializeFilters(),
                status: 'failed',
                message: $message,
            ));
        } finally {
            FetchGate::leave($cacheKey);
        }
    }

    public static function cacheKey(
        string $siteId,
        DatabaseBrowseKind $kind,
        ?string $table,
        ?DatabaseRowQuery $rowQuery,
    ): string {
        // Hashed, because names can hold the separator.
        return implode(':', [
            'site_db',
            $siteId,
            $kind->value,
            hash('xxh128', json_encode([$table, $rowQuery?->fingerprint()], JSON_THROW_ON_ERROR)),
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
