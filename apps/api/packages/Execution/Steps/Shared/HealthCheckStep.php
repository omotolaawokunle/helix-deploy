<?php

declare(strict_types=1);

namespace App\Packages\Execution\Steps\Shared;

use App\Modules\Sites\Enums\SslStatus;
use App\Modules\Sites\Services\NginxMaintenanceConfig;
use App\Packages\Execution\DeploymentContext;
use App\Packages\Execution\Exceptions\DeploymentStepFailedException;
use App\Packages\Execution\Exceptions\HealthCheckFailedException;
use App\Packages\Execution\Steps\BaseDeploymentStep;
use Illuminate\Support\Sleep;

/**
 * Requests the site once it is live. Any 2xx or 3xx answer is healthy; a few attempts
 * are made because services may still be restarting.
 */
final class HealthCheckStep extends BaseDeploymentStep
{
    public const ATTEMPTS = 5;

    public const SECONDS_BETWEEN_ATTEMPTS = 3;

    private const REQUEST_TIMEOUT_SECONDS = 10;

    private const COMMAND_NOT_FOUND = 127;

    public function name(): string
    {
        return 'health-check';
    }

    public function run(DeploymentContext $ctx): void
    {
        $url = $this->url($ctx);
        $command = $this->command($ctx, $url);

        for ($attempt = 1; ; $attempt++) {
            $ctx->assertNotCancelled();
            $result = $ctx->ssh->run($command, null, self::REQUEST_TIMEOUT_SECONDS + 10);
            $ctx->assertNotCancelled();

            // Says nothing about the site, so it must not count as unhealthy (and must
            // not roll a good release back).
            if ($result->exitCode === self::COMMAND_NOT_FOUND) {
                throw new DeploymentStepFailedException(
                    'The health check could not run because curl is not installed on the server.',
                    $result,
                    $this->name(),
                );
            }

            $status = (int) trim($result->stdout);

            if ($result->successful() && $status >= 200 && $status < 400) {
                $ctx->log(sprintf('GET %s returned %d.', $url, $status));

                return;
            }

            $problem = $status > 0
                ? sprintf('returned %d', $status)
                : 'did not respond'.(trim($result->stderr) !== '' ? ' ('.trim($result->stderr).')' : '');

            $ctx->log(sprintf('Attempt %d of %d: GET %s %s.', $attempt, self::ATTEMPTS, $url, $problem));

            if ($attempt >= self::ATTEMPTS) {
                throw new HealthCheckFailedException(
                    sprintf('Health check failed: GET %s %s after %d attempts.', $url, $problem, self::ATTEMPTS),
                    $result,
                    $this->name(),
                );
            }

            Sleep::for(self::SECONDS_BETWEEN_ATTEMPTS)->seconds();
        }
    }

    private function url(DeploymentContext $ctx): string
    {
        $scheme = $ctx->site->ssl_status === SslStatus::ACTIVE ? 'https' : 'http';

        return $scheme.'://'.$ctx->site->domain.'/'.ltrim((string) $ctx->site->health_check_path, '/');
    }

    /**
     * --resolve sends the request to this server whatever DNS says, so a CDN cache or a
     * record that points elsewhere cannot hide a broken release. Certificates are not
     * verified (-k): expiry is tracked separately and origin certificates are often private.
     */
    private function command(DeploymentContext $ctx, string $url): string
    {
        $port = str_starts_with($url, 'https://') ? 443 : 80;
        // Deploying during maintenance is normal; check the site behind the notice.
        $maintenance = $ctx->site->activeMaintenance();

        return sprintf(
            "curl -gsSk -o /dev/null -w '%%{http_code}' --max-time %d%s --resolve %s %s",
            self::REQUEST_TIMEOUT_SECONDS,
            $maintenance !== null
                ? ' -b '.$this->shellQuote(NginxMaintenanceConfig::COOKIE.'='.$maintenance['secret'])
                : '',
            $this->shellQuote($ctx->site->domain.':'.$port.':127.0.0.1'),
            $this->shellQuote($url),
        );
    }
}
