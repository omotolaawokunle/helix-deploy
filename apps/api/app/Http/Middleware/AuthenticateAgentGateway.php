<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Packages\Agent\AgentGateway;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * For requests that only the agent gateway makes.
 */
class AuthenticateAgentGateway
{
    public function __construct(private readonly AgentGateway $gateway) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Not 404, which would tell the gateway that the agent is unknown.
        abort_unless($this->gateway->acceptsSecret($request->bearerToken()), 401);

        return $next($request);
    }
}
