<?php

declare(strict_types=1);

namespace App\Modules\Sites\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Credentials\Enums\CredentialType;
use App\Modules\Credentials\Models\Credential;
use App\Modules\Servers\Actions\ListServerServiceCredentialsAction;
use App\Modules\Servers\Resources\ServerServiceCredentialResource;
use App\Modules\Shared\Support\FetchGate;
use App\Modules\Sites\Actions\EnvVarActions\BulkUpdateEnvVarsAction;
use App\Modules\Sites\Actions\EnvVarActions\CreateEnvVarAction;
use App\Modules\Sites\Actions\EnvVarActions\DeleteEnvVarAction;
use App\Modules\Sites\Actions\EnvVarActions\RevealAllEnvVarsAction;
use App\Modules\Sites\Actions\EnvVarActions\RevealEnvVarAction;
use App\Modules\Sites\Actions\EnvVarActions\UpdateEnvVarAction;
use App\Modules\Sites\Jobs\ApplyEnvVarsPullJob;
use App\Modules\Sites\Jobs\FetchEnvVarsPullPreviewJob;
use App\Modules\Sites\Jobs\SyncEnvVarsJob;
use App\Modules\Sites\Models\Site;
use App\Modules\Sites\Requests\ApplyEnvVarsPullRequest;
use App\Modules\Sites\Requests\BulkUpdateEnvVarsRequest;
use App\Modules\Sites\Requests\FetchEnvVarsPullPreviewRequest;
use App\Modules\Sites\Requests\StoreEnvVarRequest;
use App\Modules\Sites\Requests\UpdateEnvVarRequest;
use App\Modules\Sites\Resources\EnvVarPullPreviewResource;
use App\Modules\Sites\Resources\EnvVarResource;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class EnvVarController extends Controller
{
    public function index(string $site): \Illuminate\Http\Resources\Json\AnonymousResourceCollection
    {
        $siteModel = $this->resolveSite($site);
        $this->authorize('view', $siteModel);

        $org = $siteModel->organization;
        abort_if($org === null, 404);

        $credentials = Credential::query()
            ->forOrganization($org)
            ->where('credentialable_type', $siteModel->getMorphClass())
            ->where('credentialable_id', (string) $siteModel->getKey())
            ->ofType(CredentialType::ENV_VAR)
            ->with('referencedCredential')
            ->orderBy('name')
            ->get();

        return EnvVarResource::collection($credentials);
    }

    public function store(
        string $site,
        StoreEnvVarRequest $request,
        CreateEnvVarAction $createEnvVarAction,
    ): EnvVarResource {
        $siteModel = $this->resolveSite($site);
        $this->authorize('manageEnvVars', $siteModel);

        $org = $siteModel->organization;
        abort_if($org === null, 404);

        $actor = $request->user();
        abort_unless($actor !== null, 401);

        $validated = $request->validated();
        $value = $validated['value'] ?? null;

        $credential = $createEnvVarAction->execute(
            site: $siteModel,
            org: $org,
            actor: $actor,
            key: (string) $validated['key'],
            value: is_string($value) && $value !== '' ? $value : null,
            referencedCredentialId: isset($validated['referencedCredentialId'])
                ? (string) $validated['referencedCredentialId']
                : null,
        );

        return EnvVarResource::make($credential);
    }

    public function update(
        string $site,
        string $credential,
        UpdateEnvVarRequest $request,
        UpdateEnvVarAction $updateEnvVarAction,
    ): EnvVarResource {
        $siteModel = $this->resolveSite($site);
        $this->authorize('manageEnvVars', $siteModel);

        $org = $siteModel->organization;
        abort_if($org === null, 404);

        $credentialModel = $this->resolveCredential($credential, $siteModel, $org);

        $credentialModel = $updateEnvVarAction->execute(
            site: $siteModel,
            org: $org,
            credential: $credentialModel,
            value: (string) $request->validated('value'),
        );

        return EnvVarResource::make($credentialModel);
    }

    public function destroy(
        string $site,
        string $credential,
        Request $request,
        DeleteEnvVarAction $deleteEnvVarAction,
    ): JsonResponse {
        $siteModel = $this->resolveSite($site);
        $this->authorize('manageEnvVars', $siteModel);

        $org = $siteModel->organization;
        abort_if($org === null, 404);

        $credentialModel = $this->resolveCredential($credential, $siteModel, $org);

        $deleteEnvVarAction->execute($siteModel, $org, $credentialModel);

        return response()->json(status: 204);
    }

    public function reveal(
        string $site,
        string $credential,
        Request $request,
        RevealEnvVarAction $revealEnvVarAction,
    ): JsonResponse {
        $siteModel = $this->resolveSite($site);
        $this->authorize('revealEnvVar', $siteModel);

        $org = $siteModel->organization;
        abort_if($org === null, 404);

        $credentialModel = $this->resolveCredential($credential, $siteModel, $org);

        $value = $revealEnvVarAction->execute($siteModel, $org, $credentialModel);

        return response()->json([
            'data' => [
                'id' => (string) $credentialModel->getKey(),
                'key' => $credentialModel->name,
                'value' => $value,
            ],
        ]);
    }

    public function revealAll(string $site, RevealAllEnvVarsAction $revealAllEnvVarsAction): JsonResponse
    {
        $siteModel = $this->resolveSite($site);
        $this->authorize('revealEnvVar', $siteModel);

        $org = $siteModel->organization;
        abort_if($org === null, 404);

        return response()
            ->json(['data' => $revealAllEnvVarsAction->execute($siteModel, $org)])
            ->header('Cache-Control', 'no-store, private');
    }

    public function bulkUpdate(
        string $site,
        BulkUpdateEnvVarsRequest $request,
        BulkUpdateEnvVarsAction $bulkUpdateEnvVarsAction,
    ): JsonResponse {
        $siteModel = $this->resolveSite($site);
        $this->authorize('manageEnvVars', $siteModel);

        $org = $siteModel->organization;
        abort_if($org === null, 404);

        return response()->json([
            'data' => $bulkUpdateEnvVarsAction->execute(
                site: $siteModel,
                org: $org,
                set: $request->valuesToSet(),
                delete: $request->namesToDelete(),
            ),
        ]);
    }

    public function sync(string $site, Request $request): JsonResponse
    {
        $siteModel = $this->resolveSite($site);
        $this->authorize('syncEnvVars', $siteModel);

        SyncEnvVarsJob::dispatch((string) $siteModel->getKey());

        return response()->json([
            'message' => 'Environment variable sync has been queued.',
        ], 202);
    }

    public function pullPreview(string $site, FetchEnvVarsPullPreviewRequest $request): JsonResponse
    {
        $siteModel = $this->resolveSite($site);
        $this->authorize('pullEnvVars', $siteModel);

        $cacheKey = FetchEnvVarsPullPreviewJob::cacheKey((string) $siteModel->getKey());

        if ($request->shouldRefresh()) {
            Cache::forget($cacheKey);
        }

        /** @var array{status: string, diff?: array<string, mixed>, message?: string}|null $cached */
        $cached = Cache::get($cacheKey);

        if ($cached === null) {
            if (FetchGate::enter($cacheKey)) {
                FetchEnvVarsPullPreviewJob::dispatch((string) $siteModel->getKey());
                AuditLog::record(operation: 'env_vars.pull_previewed', resource: $siteModel);
            }

            return (new EnvVarPullPreviewResource([
                'status' => 'loading',
            ]))->response();
        }

        return (new EnvVarPullPreviewResource([
            'status' => $cached['status'],
            'diff' => $cached['diff'] ?? null,
            'message' => $cached['message'] ?? null,
        ]))->response();
    }

    public function pull(string $site, ApplyEnvVarsPullRequest $request): JsonResponse
    {
        $siteModel = $this->resolveSite($site);
        $this->authorize('pullEnvVars', $siteModel);

        ApplyEnvVarsPullJob::dispatch(
            siteId: (string) $siteModel->getKey(),
            strategy: $request->strategy(),
        );

        return response()->json([
            'message' => 'Environment variable pull has been queued.',
        ], 202);
    }

    public function linkableCredentials(
        string $site,
        ListServerServiceCredentialsAction $listServerServiceCredentialsAction,
    ): \Illuminate\Http\Resources\Json\AnonymousResourceCollection {
        $siteModel = $this->resolveSite($site);
        $this->authorize('manageEnvVars', $siteModel);

        $org = $siteModel->organization;
        abort_if($org === null, 404);

        $server = $siteModel->server;
        abort_if($server === null, 404);

        return ServerServiceCredentialResource::collection(
            $listServerServiceCredentialsAction->execute($server, $org, withDatabaseUsers: true),
        );
    }

    private function resolveSite(string $siteId): Site
    {
        $site = Site::query()
            ->withoutGlobalScope('owned_by_organization')
            ->whereKey($siteId)
            ->first();

        if ($site === null) {
            throw (new ModelNotFoundException())->setModel(Site::class, [$siteId]);
        }

        return $site;
    }

    private function resolveCredential(
        string $credentialId,
        Site $site,
        \App\Modules\Organizations\Models\Organization $org,
    ): Credential {
        $credential = Credential::query()
            ->forOrganization($org)
            ->whereKey($credentialId)
            ->first();

        if ($credential === null) {
            throw (new ModelNotFoundException())->setModel(Credential::class, [$credentialId]);
        }

        if (
            $credential->type !== CredentialType::ENV_VAR
            || (string) $credential->credentialable_id !== (string) $site->getKey()
            || $credential->credentialable_type !== $site->getMorphClass()
        ) {
            throw (new ModelNotFoundException())->setModel(Credential::class, [$credentialId]);
        }

        return $credential;
    }
}
