<?php

declare(strict_types=1);

namespace App\Modules\Servers\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Servers\Actions\EnrollAgentAction;
use App\Modules\Servers\Models\ServerAgent;
use App\Modules\Servers\Requests\EnrollAgentRequest;
use App\Modules\Servers\Support\AgentPanelUrl;
use Illuminate\Http\JsonResponse;

/**
 * Requests from agents and the gateway, not from users. They are described in
 * apps/agent/PROTOCOL.md and use its names.
 */
class AgentController extends Controller
{
    public function enroll(EnrollAgentRequest $request, EnrollAgentAction $action, AgentPanelUrl $panelUrl): JsonResponse
    {
        $agent = $action->execute($request->string('token')->value(), $request->string('public_key')->value(), [
            'version' => $request->string('agent_version')->value(),
            'hostname' => $request->input('hostname'),
            'arch' => $request->input('arch'),
        ]);

        return response()->json([
            'agent_id' => $agent->agent_id,
            'connect_url' => $panelUrl->connectUrl(),
        ]);
    }

    /**
     * Gives the gateway the key to check an agent with. This does not show that the agent is
     * online, because it has not been checked yet.
     */
    public function authorizeConnection(string $agentId): JsonResponse
    {
        $agent = ServerAgent::query()->where('agent_id', $agentId)->first();
        abort_if($agent === null, 404);

        return response()->json(['public_key' => $agent->public_key]);
    }
}
