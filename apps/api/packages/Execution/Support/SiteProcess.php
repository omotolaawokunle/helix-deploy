<?php

declare(strict_types=1);

namespace App\Packages\Execution\Support;

use App\Modules\Sites\Models\Site;
use App\Modules\Sites\Services\SiteDeployPathResolver;

/**
 * The files that keep a Node.js or Go site running: a PM2 configuration or a systemd unit.
 *
 * HelixDeploy only changes what it wrote itself. Someone who set up the process by hand
 * keeps their own settings.
 */
final class SiteProcess
{
    public const MARKER = 'Written by HelixDeploy. Every deployment replaces it.';

    public readonly string $name;

    private readonly string $shared;

    private readonly string $current;

    public function __construct(private readonly Site $site)
    {
        $paths = app(SiteDeployPathResolver::class);
        $this->name = $site->systemName();
        $this->shared = $paths->sharedDirectory($site);
        $this->current = $paths->currentPath($site);
    }

    public function pm2ConfigPath(): string
    {
        return $this->shared.'/helix-pm2.config.cjs';
    }

    public function errorLogPath(): string
    {
        return $this->shared.'/logs/error.log';
    }

    /**
     * PM2 reads this again at each start, so it needs no copy of the secrets in .env. The
     * values there are quoted by EnvFileManager.
     */
    public function pm2Config(): string
    {
        $marker = self::MARKER;
        $json = static fn (mixed $value): string => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $name = $json($this->name);
        $current = $json($this->current);
        $outLog = $json($this->shared.'/logs/out.log');
        $errorLog = $json($this->errorLogPath());
        // Nginx passes requests to this port, whatever .env says.
        $port = $json($this->site->app_port === null ? [] : ['PORT' => (string) $this->site->app_port]);

        return <<<JS
// {$marker}
const escapes = { n: '\\n', r: '\\r', t: '\\t' }
const env = {}
for (const line of require('fs').readFileSync(__dirname + '/.env', 'utf8').split('\\n')) {
  const match = /^([^=]+)="(.*)"$/.exec(line)
  if (match) env[match[1]] = match[2].replace(/\\\\(.)/g, (_, c) => escapes[c] ?? c)
}

module.exports = {
  apps: [{
    name: {$name},
    cwd: {$current},
    script: 'npm',
    args: 'start',
    env: { NODE_ENV: 'production', ...env, ...{$port} },
    out_file: {$outLog},
    error_file: {$errorLog},
  }],
}

JS;
    }

    public function serviceName(): string
    {
        return $this->site->go_service_name ?? $this->name;
    }

    public function binaryPath(): string
    {
        return $this->site->go_binary_path ?? '/usr/local/bin/'.$this->name;
    }

    public function unitPath(): string
    {
        return '/etc/systemd/system/'.$this->serviceName().'.service';
    }

    public function unit(string $user): string
    {
        $marker = self::MARKER;
        // After EnvironmentFile, which would win over Environment.
        $port = $this->site->app_port === null ? '' : '/usr/bin/env PORT='.$this->site->app_port.' ';

        return <<<INI
# {$marker}
[Unit]
Description={$this->name}
After=network-online.target
Wants=network-online.target

[Service]
User={$user}
WorkingDirectory={$this->current}
EnvironmentFile={$this->shared}/.env
ExecStart={$port}{$this->binaryPath()}
Restart=always
RestartSec=2

[Install]
WantedBy=multi-user.target

INI;
    }
}
