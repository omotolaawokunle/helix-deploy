<?php

declare(strict_types=1);

namespace App\Modules\Sites\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Sites\Jobs\BrowseSiteDatabaseJob;
use App\Modules\Sites\Models\Site;
use App\Modules\Sites\Requests\BrowseSiteDatabaseRowsRequest;
use App\Modules\Sites\Requests\BrowseSiteDatabaseTablesRequest;
use App\Modules\Sites\Resources\SiteDatabaseBrowseResource;
use App\Packages\DatabaseBrowser\DTOs\DatabaseRowQuery;
use App\Packages\DatabaseBrowser\Enums\DatabaseBrowseKind;
use App\Packages\DatabaseBrowser\Support\BrowsePayload;
use App\Packages\DatabaseBrowser\Support\BrowseRequestGate;
use App\Packages\DatabaseBrowser\Validation\SqlIdentifierValidator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

class SiteDatabaseController extends Controller
{
    private const ROW_OPERATIONS = [
        'rows' => 'database.browsed',
        'count' => 'database.rows_counted',
        'value' => 'database.value_read',
    ];

    public function tables(string $site, BrowseSiteDatabaseTablesRequest $request): JsonResponse
    {
        $siteModel = $this->resolveSite($site);
        $this->authorize('browseDatabase', $siteModel);

        return $this->respond(
            site: $siteModel,
            kind: DatabaseBrowseKind::TABLES,
            table: null,
            rowQuery: null,
            refresh: $request->shouldRefresh(),
            auditOperation: 'database.tables_listed',
            auditMetadata: ['mode' => 'site', 'site_id' => (string) $siteModel->getKey()],
        );
    }

    public function rows(string $site, string $table, BrowseSiteDatabaseRowsRequest $request): JsonResponse
    {
        return $this->readTable(DatabaseBrowseKind::ROWS, $site, $table, $request);
    }

    public function count(string $site, string $table, BrowseSiteDatabaseRowsRequest $request): JsonResponse
    {
        return $this->readTable(DatabaseBrowseKind::COUNT, $site, $table, $request);
    }

    public function value(string $site, string $table, BrowseSiteDatabaseRowsRequest $request): JsonResponse
    {
        return $this->readTable(DatabaseBrowseKind::VALUE, $site, $table, $request);
    }

    private function readTable(
        DatabaseBrowseKind $kind,
        string $site,
        string $table,
        BrowseSiteDatabaseRowsRequest $request,
    ): JsonResponse {
        $siteModel = $this->resolveSite($site);
        $this->authorize('browseDatabase', $siteModel);
        app(SqlIdentifierValidator::class)->assertTableName($table);

        $rowQuery = $request->rowQuery();

        return $this->respond(
            site: $siteModel,
            kind: $kind,
            table: $table,
            rowQuery: $rowQuery,
            refresh: $request->shouldRefresh(),
            auditOperation: self::ROW_OPERATIONS[$kind->value],
            auditMetadata: [
                'mode' => 'site',
                'site_id' => (string) $siteModel->getKey(),
                'table' => $table,
                ...$rowQuery->toArray(),
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $auditMetadata
     */
    private function respond(
        Site $site,
        DatabaseBrowseKind $kind,
        ?string $table,
        ?DatabaseRowQuery $rowQuery,
        bool $refresh,
        string $auditOperation,
        array $auditMetadata,
    ): JsonResponse {
        $org = $site->organization;
        abort_if($org === null, 404);

        $cacheKey = BrowseSiteDatabaseJob::cacheKey((string) $site->getKey(), $kind, $table, $rowQuery);

        if ($refresh) {
            Cache::forget($cacheKey);
        }

        /** @var array<string, mixed>|null $cached */
        $cached = Cache::get($cacheKey);

        if ($cached === null) {
            if (BrowseRequestGate::enter($cacheKey)) {
                BrowseSiteDatabaseJob::dispatch(
                    siteId: (string) $site->getKey(),
                    organizationId: (string) $org->getKey(),
                    kind: $kind,
                    table: $table,
                    rowQuery: $rowQuery,
                );

                AuditLog::record(
                    operation: $auditOperation,
                    resource: $site,
                    metadata: $auditMetadata,
                );
            }

            return (new SiteDatabaseBrowseResource($this->resourcePayload(
                kind: $kind,
                table: $table,
                rowQuery: $rowQuery,
                status: 'loading',
            )))->response();
        }

        return (new SiteDatabaseBrowseResource([
            ...$cached,
            ...$this->resourcePayload(
                kind: $kind,
                table: $table ?? ($cached['table'] ?? null),
                rowQuery: $rowQuery,
                status: (string) ($cached['status'] ?? 'ready'),
            ),
        ]))->response();
    }

    /**
     * @return array<string, mixed>
     */
    private function resourcePayload(
        DatabaseBrowseKind $kind,
        ?string $table,
        ?DatabaseRowQuery $rowQuery,
        string $status,
    ): array {
        return [
            'status' => $status,
            'kind' => $kind->value,
            'table' => $table,
            ...BrowsePayload::query($rowQuery),
        ];
    }

    private function resolveSite(string $siteId): Site
    {
        $site = Site::query()
            ->withoutGlobalScope('owned_by_organization')
            ->whereKey($siteId)
            ->first();

        if ($site === null) {
            throw (new ModelNotFoundException)->setModel(Site::class, [$siteId]);
        }

        return $site;
    }
}
