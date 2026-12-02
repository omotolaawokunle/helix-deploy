<?php

declare(strict_types=1);

namespace App\Packages\Agent;

use App\Modules\Servers\Support\AgentPanelUrl;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\ServiceProvider;

class AgentPackageServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(AgentGateway::class, static fn (Application $app): AgentGateway => new AgentGateway(
            $app->make(Factory::class),
            (string) config('helixdeploy.agent.gateway_url'),
            (string) config('helixdeploy.agent.gateway_secret'),
        ));
        $this->app->bind(AgentPanelUrl::class, static fn (): AgentPanelUrl => new AgentPanelUrl(
            (string) config('helixdeploy.agent.panel_url'),
        ));
    }
}
