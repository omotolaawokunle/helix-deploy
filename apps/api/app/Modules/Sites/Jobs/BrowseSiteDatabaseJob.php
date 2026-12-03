<?php

declare(strict_types=1);

namespace App\Modules\Sites\Jobs;

use App\Modules\Credentials\CredentialVault;
use App\Modules\Sites\Events\SiteDatabaseBrowseReady;
use App\Modules\Sites\Models\Site;
use App\Modules\Sites\Services\SiteDatabaseConnectionResolver;
use App\Packages\DatabaseBrowser\Contracts\ReadOnlyDatabaseClientInterface;
use App\Packages\DatabaseBrowser\DTOs\DatabaseRowQuery;
use App\Packages\DatabaseBrowser\Enums\DatabaseBrowseKind;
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
        SSHManager $sshManager,
        CredentialVault $credentialVault,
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
            $connection = $sshManager->connect($server, $credentialVault)->connect();

            try {
                $database = (string) $config->database;

                $payload = match ($this->kind) {
                    DatabaseBrowseKind::TABLES => BrowsePayload::tables(
                        $database,
                        $databaseClient->listTables($connection, $config, $database),
                    ),
                    DatabaseBrowseKind::ROWS => BrowsePayload::rows(
                        $database,
                        (string) $this->table,
                        $databaseClient->fetchRows(
                            $connection,
                            $config,
                            $database,
                            (string) $this->table,
                            $this->rowQuery ?? new DatabaseRowQuery,
                        ),
                    ),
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
            BrowseRequestGate::leave($cacheKey);
        }
    }

    public static function cacheKey(
        string $siteId,
        DatabaseBrowseKind $kind,
        ?string $table,
        ?DatabaseRowQuery $rowQuery,
    ): string {
        return implode(':', array_filter([
            'site_db',
            $siteId,
            $kind->value,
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
