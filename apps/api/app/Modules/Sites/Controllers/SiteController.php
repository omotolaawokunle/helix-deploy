<?php

declare(strict_types=1);

namespace App\Modules\Sites\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Deployments\Models\Deployment;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Servers\Models\Server;
use App\Modules\Sites\Actions\ClaimSiteAction;
use App\Modules\Sites\Actions\CreateSiteAction;
use App\Modules\Sites\Actions\DeleteSiteAction;
use App\Modules\Sites\Actions\ReapplySiteNginxConfigAction;
use App\Modules\Sites\Actions\RotateSiteWebhookSecretAction;
use App\Modules\Sites\Actions\UpdateSiteAutoDeployAction;
use App\Modules\Sites\DTOs\ClaimSiteDTO;
use App\Modules\Sites\Enums\DeployMode;
use App\Modules\Sites\Enums\DockerBuildMode;
use App\Modules\Sites\Enums\GitProvider;
use App\Modules\Sites\Enums\Runtime;
use App\Modules\Sites\Enums\SiteStatus;
use App\Modules\Sites\Events\SiteProvisioningStarted;
use App\Modules\Sites\Exceptions\NginxConfigInvalidException;
use App\Modules\Sites\Jobs\CreateSiteJob;
use App\Modules\Sites\Jobs\DeleteSiteJob;
use App\Modules\Sites\Models\Site;
use App\Modules\Sites\Requests\ClaimSiteRequest;
use App\Modules\Sites\Requests\StoreSiteRequest;
use App\Modules\Sites\Requests\UpdateSiteRequest;
use App\Modules\Sites\Resources\SiteResource;
use App\Modules\Sites\Services\GitProviderService;
use App\Modules\Sites\Services\SiteTableFilterService;
use App\Modules\Teams\Contracts\TeamProjectVisibilityServiceInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SiteController extends Controller
{
    public function index(
        Organization $org,
        Request $request,
        SiteTableFilterService $tableFilterService,
        TeamProjectVisibilityServiceInterface $visibilityService,
    ): \Illuminate\Http\Resources\Json\AnonymousResourceCollection {
        $this->authorize('viewAny', [Site::class, $org]);

        $query = Site::query()
            ->withoutGlobalScope('owned_by_organization')
            ->where('organization_id', (string) $org->getKey())
            ->with(['environment', 'server.environment', 'latestDeployment.triggeredBy']);

        $this->limitToVisibleProjects($query, $request, $org, $visibilityService);

        $sites = $tableFilterService->paginate(
            query: $query,
            request: $request,
        );

        return SiteResource::collection($sites);
    }

    public function indexForServer(
        string $server,
        Request $request,
        SiteTableFilterService $tableFilterService,
        TeamProjectVisibilityServiceInterface $visibilityService,
    ): \Illuminate\Http\Resources\Json\AnonymousResourceCollection {
        $serverModel = $this->resolveServer($server);
        $this->authorize('view', $serverModel);

        $query = Site::query()
            ->withoutGlobalScope('owned_by_organization')
            ->where('server_id', (string) $serverModel->getKey())
            ->where('organization_id', (string) $serverModel->organization_id)
            ->with(['environment', 'server.environment']);

        $org = $serverModel->organization;
        abort_unless($org instanceof Organization, 404);

        $this->limitToVisibleProjects($query, $request, $org, $visibilityService);

        $sites = $tableFilterService->paginate(
            query: $query,
            request: $request,
        );

        return SiteResource::collection($sites);
    }

    public function store(
        string $server,
        StoreSiteRequest $request,
        CreateSiteAction $createSiteAction,
    ): \Illuminate\Http\JsonResponse {
        $serverModel = $this->resolveServer($server);
        $org = $serverModel->organization;
        abort_if($org === null, 404);

        $this->authorize('create', [Site::class, $org]);

        $actor = $request->user();
        abort_unless($actor !== null, 401);

        $site = $createSiteAction->execute(
            server: $serverModel,
            org: $org,
            actor: $actor,
            dto: $request->toDto(),
        );

        CreateSiteJob::dispatch(
            siteId: (string) $site->getKey(),
            actorId: (string) $actor->getKey(),
        );

        event(new SiteProvisioningStarted($site));

        return SiteResource::make($site)
            ->additional([
                'channel' => 'server.'.$serverModel->getKey().'.sites',
            ])
            ->response()
            ->setStatusCode(202);
    }

    public function show(string $site): SiteResource
    {
        $siteModel = $this->resolveSite($site);
        $this->authorize('view', $siteModel);

        // The site page's Overview shows the server and the latest deployment.
        return SiteResource::make($siteModel->load(['server.environment', 'latestDeployment.triggeredBy']));
    }

    public function update(
        string $site,
        UpdateSiteRequest $request,
        UpdateSiteAutoDeployAction $updateSiteAutoDeployAction,
        ReapplySiteNginxConfigAction $reapplySiteNginxConfigAction,
    ): SiteResource|JsonResponse {
        $siteModel = $this->resolveSite($site);
        $this->authorize('update', $siteModel);

        $validated = $request->validated();
        $revealedWebhookSecret = null;
        $previousPhpVersion = $siteModel->php_version;
        $auditBefore = $this->auditedSiteState($siteModel);

        if (array_key_exists('deployBranch', $validated)) {
            $siteModel->deploy_branch = (string) $validated['deployBranch'];
        }

        if (array_key_exists('repositoryUrl', $validated)) {
            $siteModel->repository_url = $validated['repositoryUrl'];
        }

        if (array_key_exists('repositoryProvider', $validated)) {
            $siteModel->repository_provider = $validated['repositoryProvider'];
        }

        if (array_key_exists('deployMode', $validated)) {
            $siteModel->deploy_mode = DeployMode::from((string) $validated['deployMode']);

            if ($siteModel->deploy_mode === DeployMode::GIT) {
                $siteModel->docker_build_mode = null;
            }
        }

        if (array_key_exists('dockerBuildMode', $validated)) {
            $siteModel->docker_build_mode = $validated['dockerBuildMode'] !== null
                ? DockerBuildMode::from((string) $validated['dockerBuildMode'])
                : null;
        } elseif (
            array_key_exists('deployMode', $validated)
            && $siteModel->deploy_mode === DeployMode::DOCKER
            && $siteModel->docker_build_mode === null
        ) {
            $siteModel->docker_build_mode = DockerBuildMode::BUILD;
        }

        if (array_key_exists('autoDeployEnabled', $validated)) {
            try {
                $result = $updateSiteAutoDeployAction->execute(
                    site: $siteModel,
                    actor: $request->user() ?? abort(401),
                    enabled: (bool) $validated['autoDeployEnabled'],
                );
            } catch (\InvalidArgumentException $exception) {
                abort(422, $exception->getMessage());
            }

            $siteModel = $result->site;
            $revealedWebhookSecret = $result->revealedWebhookSecret;
        }

        if (array_key_exists('preDeployScript', $validated)) {
            $siteModel->pre_deploy_script = $validated['preDeployScript'];
        }

        if (array_key_exists('postDeployScript', $validated)) {
            $siteModel->post_deploy_script = $validated['postDeployScript'];
        }

        if (array_key_exists('preBuildScript', $validated)) {
            $siteModel->pre_build_script = $validated['preBuildScript'];
        }

        if (array_key_exists('buildStrategy', $validated)) {
            $siteModel->build_strategy = (string) $validated['buildStrategy'];
        }

        if (array_key_exists('buildRunnerId', $validated)) {
            $siteModel->build_runner_id = $validated['buildRunnerId'];
        } elseif (array_key_exists('buildStrategy', $validated) && $validated['buildStrategy'] !== 'runner') {
            $siteModel->build_runner_id = null;
        }

        if (array_key_exists('runMigrations', $validated)) {
            $siteModel->run_migrations = (bool) $validated['runMigrations'];
        }

        if (array_key_exists('buildAssets', $validated)) {
            $siteModel->build_assets = (bool) $validated['buildAssets'];
        }

        if (array_key_exists('healthCheckEnabled', $validated)) {
            $siteModel->health_check_enabled = (bool) $validated['healthCheckEnabled'];
        }

        if (array_key_exists('healthCheckPath', $validated)) {
            $siteModel->health_check_path = (string) $validated['healthCheckPath'];
        }

        if (array_key_exists('autoRollbackEnabled', $validated)) {
            $siteModel->auto_rollback_enabled = (bool) $validated['autoRollbackEnabled'];

            if ($siteModel->auto_rollback_enabled && ! $siteModel->supportsAutoRollback()) {
                abort(422, 'Automatic rollback is not available for Docker sites.');
            }
        }

        if (array_key_exists('dockerImage', $validated)) {
            $siteModel->docker_image = $validated['dockerImage'];
        }

        if (array_key_exists('dockerRegistry', $validated)) {
            $siteModel->docker_registry = $validated['dockerRegistry'];
        }

        if (array_key_exists('dockerComposePath', $validated)) {
            $siteModel->docker_compose_path = $validated['dockerComposePath'];
        }

        if (array_key_exists('composeProjectName', $validated)) {
            $siteModel->compose_project_name = $validated['composeProjectName'];
        }

        if (array_key_exists('pipelineId', $validated)) {
            $siteModel->pipeline_id = $validated['pipelineId'];
        }

        if (array_key_exists('phpVersion', $validated)) {
            $siteModel->php_version = $validated['phpVersion'] !== null
                ? (string) $validated['phpVersion']
                : null;
        }

        if ((bool) $siteModel->auto_deploy_enabled && ! $siteModel->canAutoDeploy()) {
            abort(
                422,
                'Disable auto deploy or configure a repository and deploy branch before using this deploy mode.',
            );
        }

        $siteModel->save();
        $siteModel = $siteModel->refresh();

        $this->recordSiteUpdate($siteModel, $auditBefore);

        $phpVersionChanged = array_key_exists('phpVersion', $validated)
            && $siteModel->runtime === Runtime::PHP
            && $siteModel->php_version !== $previousPhpVersion;

        if ($phpVersionChanged) {
            $actor = $request->user();
            abort_unless($actor !== null, 401);

            try {
                $siteModel = $reapplySiteNginxConfigAction->execute($siteModel, $actor);
            } catch (NginxConfigInvalidException $exception) {
                return response()->json([
                    'message' => 'PHP version saved, but nginx configuration reapply failed.',
                    'error' => $exception->nginxTestOutput,
                    'code' => 'NGINX_REAPPLY_FAILED',
                ], 422);
            }
        }

        $resource = SiteResource::make($siteModel->refresh());

        if ($revealedWebhookSecret !== null) {
            return $resource->additional(['webhookSecret' => $revealedWebhookSecret]);
        }

        return $resource;
    }

    public function rotateWebhookSecret(
        string $site,
        Request $request,
        RotateSiteWebhookSecretAction $rotateSiteWebhookSecretAction,
    ): JsonResponse {
        $siteModel = $this->resolveSite($site);
        $this->authorize('update', $siteModel);

        $actor = $request->user();
        abort_unless($actor !== null, 401);

        try {
            $secret = $rotateSiteWebhookSecretAction->execute($siteModel, $actor);
        } catch (\InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json([
            'data' => [
                'webhookSecret' => $secret,
                'webhookUrl' => SiteResource::make($siteModel->refresh())->toArray($request)['webhookUrl'] ?? null,
            ],
        ]);
    }

    public function claim(
        string $site,
        ClaimSiteRequest $request,
        ClaimSiteAction $claimSiteAction,
    ): SiteResource|JsonResponse {
        $siteModel = $this->resolveSite($site);
        $this->authorize('update', $siteModel);

        $actor = $request->user();
        abort_unless($actor !== null, 401);

        try {
            $result = $claimSiteAction->execute(
                site: $siteModel,
                actor: $actor,
                dto: new ClaimSiteDTO(
                    repositoryUrl: (string) $request->validated('repositoryUrl'),
                    repositoryProvider: (string) $request->validated('repositoryProvider'),
                    deployBranch: (string) $request->validated('deployBranch'),
                    autoDeployEnabled: (bool) $request->validated('autoDeployEnabled', false),
                ),
            );
        } catch (\InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        $resource = SiteResource::make($result->site);

        if ($result->revealedWebhookSecret !== null) {
            return $resource->additional(['webhookSecret' => $result->revealedWebhookSecret]);
        }

        return $resource;
    }

    public function destroy(string $site, Request $request, DeleteSiteAction $deleteSite): JsonResponse
    {
        $siteModel = $this->resolveSite($site);
        $this->authorize('delete', $siteModel);

        $actor = $request->user();
        abort_unless($actor !== null, 401);

        $deploying = Deployment::query()
            ->withoutGlobalScope('owned_by_organization')
            ->where('site_id', (string) $siteModel->getKey())
            ->whereIn('status', Deployment::activeStatuses())
            ->exists();

        if ($deploying) {
            return response()->json([
                'message' => 'A deployment is in progress for this site. Wait for it to finish or cancel it, then delete the site.',
            ], 409);
        }

        if ($siteModel->status === SiteStatus::DISCOVERED) {
            abort_unless($deleteSite->forget($siteModel), 409, 'This site has just been claimed. Reload the page.');

            return response()->json(status: 204);
        }

        // Conditional update so a double submit cannot queue two teardowns.
        $claimed = Site::query()
            ->withoutGlobalScope('owned_by_organization')
            ->whereKey($siteModel->getKey())
            ->whereNotIn('status', [SiteStatus::DELETING->value, SiteStatus::DISCOVERED->value])
            ->update(['status' => SiteStatus::DELETING->value]);

        if ($claimed === 1) {
            AuditLog::record(operation: 'site.delete_requested', resource: $siteModel);

            DeleteSiteJob::dispatch((string) $siteModel->getKey(), (string) $actor->getKey());
        }

        return SiteResource::make($siteModel->refresh())->response()->setStatusCode(202);
    }

    /**
     * Team-scoped members only list sites in their team's projects. This also applies on a
     * server they can open, since one server can hold sites from several projects.
     *
     * @param  Builder<Site>  $query
     */
    private function limitToVisibleProjects(
        Builder $query,
        Request $request,
        Organization $org,
        TeamProjectVisibilityServiceInterface $visibilityService,
    ): void {
        $user = $request->user();
        abort_unless($user !== null, 401);

        $visibleProjectIds = $visibilityService->visibleProjectIds($user, $org);

        if ($visibleProjectIds !== null) {
            $query->whereIn('project_id', $visibleProjectIds);
        }
    }

    private function resolveServer(string $serverId): Server
    {
        $server = Server::query()
            ->withoutGlobalScope('owned_by_organization')
            ->whereKey($serverId)
            ->first();

        if ($server === null) {
            throw (new ModelNotFoundException())->setModel(Server::class, [$serverId]);
        }

        return $server;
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

    /**
     * Settings that change what runs on the server or where code comes from. Deploy
     * scripts are kept in full: they execute on production and are code, not secrets
     * (secrets belong in environment variables, which are audited separately).
     *
     * @return array<string, mixed>
     */
    private function auditedSiteState(Site $site): array
    {
        $value = static fn (mixed $attribute): mixed => $attribute instanceof \BackedEnum ? $attribute->value : $attribute;

        return [
            'repositoryUrl' => $site->repository_url,
            'repositoryProvider' => $value($site->repository_provider),
            'deployBranch' => $site->deploy_branch,
            'deployMode' => $value($site->deploy_mode),
            'autoDeployEnabled' => (bool) $site->auto_deploy_enabled,
            'pipelineId' => $site->pipeline_id,
            'buildStrategy' => $value($site->build_strategy),
            'buildRunnerId' => $site->build_runner_id,
            'preBuildScript' => $site->pre_build_script,
            'preDeployScript' => $site->pre_deploy_script,
            'postDeployScript' => $site->post_deploy_script,
            'runMigrations' => (bool) $site->run_migrations,
            'buildAssets' => (bool) $site->build_assets,
            'healthCheckEnabled' => (bool) $site->health_check_enabled,
            'healthCheckPath' => $site->health_check_path,
            'autoRollbackEnabled' => (bool) $site->auto_rollback_enabled,
            'phpVersion' => $site->php_version,
            'dockerImage' => $site->docker_image,
            'dockerRegistry' => $site->docker_registry,
            'dockerComposePath' => $site->docker_compose_path,
            'dockerBuildMode' => $value($site->docker_build_mode),
            'composeProjectName' => $site->compose_project_name,
        ];
    }

    /**
     * Records only the fields that actually changed, so the audit entry reads as a diff.
     *
     * @param array<string, mixed> $before
     */
    private function recordSiteUpdate(Site $site, array $before): void
    {
        $after = $this->auditedSiteState($site);
        $changed = array_keys(array_filter(
            $after,
            static fn (mixed $value, string $key): bool => $value !== ($before[$key] ?? null),
            ARRAY_FILTER_USE_BOTH,
        ));

        if ($changed === []) {
            return;
        }

        AuditLog::record(
            operation: 'site.updated',
            resource: $site,
            beforeState: array_intersect_key($before, array_flip($changed)),
            afterState: array_intersect_key($after, array_flip($changed)),
        );
    }
}
