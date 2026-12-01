<?php

declare(strict_types=1);

namespace App\Modules\Commands\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Commands\Jobs\RunCommandJob;
use App\Modules\Commands\Models\Command;
use App\Modules\Commands\Requests\RunCommandRequest;
use App\Modules\Commands\Resources\CommandResource;
use App\Modules\Commands\Services\CommandService;
use App\Modules\Commands\Services\CommandTableFilterService;
use App\Modules\Commands\Services\DangerousCommandGuard;
use App\Modules\Sites\Enums\SiteStatus;
use App\Modules\Sites\Models\Site;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Commands run in a site's current release (artisan, npm scripts, manage.py, …), with
 * a history of their own. Same permissions, guard and confirmation rules as server
 * commands; the site only sets the working directory and runtime binaries.
 */
final class SiteCommandController extends Controller
{
    public function index(
        string $site,
        Request $request,
        CommandTableFilterService $tableFilterService,
    ): AnonymousResourceCollection {
        $siteModel = $this->resolveSite($site);
        $this->authorize('view', $siteModel);
        $this->authorize('viewAny', [Command::class, $siteModel->server]);

        $commands = $tableFilterService->paginate(
            query: Command::query()
                ->withoutGlobalScope('owned_by_organization')
                ->where('site_id', (string) $siteModel->getKey())
                ->where('organization_id', (string) $siteModel->organization_id)
                ->with('user'),
            request: $request,
        );

        return CommandResource::collection($commands);
    }

    public function store(
        string $site,
        RunCommandRequest $request,
        DangerousCommandGuard $dangerousCommandGuard,
        CommandService $commandService,
    ): JsonResponse {
        $siteModel = $this->resolveSite($site);
        $this->authorize('view', $siteModel);

        $server = $siteModel->server;
        abort_if($server === null, 404, 'Site server not found.');
        $this->authorize('create', [Command::class, $server]);

        if (in_array($siteModel->status, [SiteStatus::PROVISIONING, SiteStatus::DELETING], true)) {
            return response()->json([
                'message' => 'Commands cannot run while the site is being provisioned or deleted.',
            ], 409);
        }

        $actor = $request->user();
        abort_unless($actor !== null, 401);

        $command = $request->command();
        $dangerousCommandGuard->check($command);

        $warningType = $dangerousCommandGuard->warningType($command);

        if ($warningType !== null && ! $request->isConfirmed()) {
            return response()->json([
                'status' => 'confirmation_required',
                'reason' => $warningType->reason(),
                'warningType' => $warningType->value,
            ]);
        }

        $organization = $siteModel->organization;
        abort_if($organization === null, 404, 'Site organization not found.');

        $record = $commandService->queue(
            server: $server,
            commandText: $command,
            actor: $actor,
            org: $organization,
            timeoutSeconds: $request->timeoutSeconds(),
            site: $siteModel,
        );

        RunCommandJob::dispatch((string) $record->getKey());

        return CommandResource::make($record)
            ->additional([
                'message' => 'Command execution has been queued.',
                'status' => 'queued',
            ])
            ->response()
            ->setStatusCode(202);
    }

    private function resolveSite(string $siteId): Site
    {
        $site = Site::query()
            ->withoutGlobalScope('owned_by_organization')
            ->with('server')
            ->whereKey($siteId)
            ->first();

        if ($site === null) {
            throw (new ModelNotFoundException())->setModel(Site::class, [$siteId]);
        }

        return $site;
    }
}
