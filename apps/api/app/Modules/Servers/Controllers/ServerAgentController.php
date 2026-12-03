<?php

declare(strict_types=1);

namespace App\Modules\Servers\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Servers\Actions\CreateAgentInstallationAction;
use App\Modules\Servers\Actions\DeleteServerSshKeyAction;
use App\Modules\Servers\Actions\RevokeAgentAction;
use App\Modules\Servers\Models\Server;
use App\Modules\Servers\Requests\CreateAgentInstallationRequest;
use App\Modules\Servers\Resources\AgentInstallationResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class ServerAgentController extends Controller
{
    /**
     * Also for servers that use SSH now. They change to the agent once it is installed.
     */
    public function store(string $server, CreateAgentInstallationRequest $request, CreateAgentInstallationAction $action): JsonResponse
    {
        $serverModel = $this->resolveServer($server);
        $this->authorize('update', $serverModel);

        $installation = $action->execute($serverModel, $request->boolean('allowRoot', $serverModel->ssh_user === 'root'));

        return AgentInstallationResource::make($installation)->response()->setStatusCode(201);
    }

    public function destroy(string $server, RevokeAgentAction $action): Response
    {
        $serverModel = $this->resolveServer($server);
        $this->authorize('update', $serverModel);

        $action->execute($serverModel);

        return response()->noContent();
    }

    /**
     * For a server that changed from SSH to the agent.
     */
    public function destroySshKey(string $server, DeleteServerSshKeyAction $action): Response
    {
        $serverModel = $this->resolveServer($server);
        $this->authorize('update', $serverModel);

        $action->execute($serverModel);

        return response()->noContent();
    }

    private function resolveServer(string $serverId): Server
    {
        return Server::query()->withoutGlobalScope('owned_by_organization')->findOrFail($serverId);
    }
}
