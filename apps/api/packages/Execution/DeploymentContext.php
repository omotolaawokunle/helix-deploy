<?php

declare(strict_types=1);

namespace App\Packages\Execution;

use App\Modules\Deployments\Events\DeploymentLogLine;
use App\Modules\BuildRunners\Models\BuildArtifact;
use App\Modules\Deployments\Models\Deployment;
use App\Modules\Deployments\Models\DeploymentStep as DeploymentStepRecord;
use App\Modules\Servers\Models\Server;
use App\Modules\Sites\Models\Site;
use App\Modules\Sites\Services\SiteDeployPathResolver;
use App\Modules\Deployments\Services\DeploymentCancellationService;
use App\Packages\Execution\Exceptions\DeploymentCancelledException;
use App\Packages\Execution\Exceptions\DeploymentStepFailedException;
use App\Packages\SSH\Contracts\SSHConnectionInterface;
use App\Packages\SSH\SSHResult;
use Illuminate\Support\Facades\DB;

class DeploymentContext
{
    private const LOG_FLUSH_SIZE = 10;

    /** @var list<string> */
    private array $logBuffer = [];

    public readonly Deployment $deployment;

    public readonly Site $site;

    public readonly Server $server;

    public readonly SSHConnectionInterface $ssh;

    public readonly string $releasePath;

    public readonly string $sharedPath;

    public readonly string $currentPath;

    public readonly string $releaseId;

    public readonly ?string $repositoryCloneUrl;

    public ?DeploymentStepRecord $currentStepRecord = null;

    public ?string $executingStepName = null;

    public ?DeploymentCancellationService $cancellation = null;

    public ?BuildArtifact $artifact = null;

    /**
     * Set once traffic may be served from this release. From then on a failed step must
     * not undo earlier ones: that would delete the files the site is running from.
     */
    public bool $releaseIsLive = false;

    public function __construct(
        Deployment $deployment,
        Site $site,
        Server $server,
        SSHConnectionInterface $ssh,
        string $releasePath,
        string $sharedPath,
        string $currentPath,
        string $releaseId,
        ?string $repositoryCloneUrl = null,
    ) {
        $this->deployment = $deployment;
        $this->site = $site;
        $this->server = $server;
        $this->ssh = $ssh;
        $this->releasePath = $releasePath;
        $this->sharedPath = $sharedPath;
        $this->currentPath = $currentPath;
        $this->releaseId = $releaseId;
        $this->repositoryCloneUrl = $repositoryCloneUrl;
    }

    public static function forDeployment(
        Deployment $deployment,
        Site $site,
        Server $server,
        SSHConnectionInterface $ssh,
        ?string $releaseId = null,
        ?string $repositoryCloneUrl = null,
    ): self {
        $paths = app(SiteDeployPathResolver::class);
        $releaseId ??= (string) $deployment->getKey();

        return new self(
            deployment: $deployment,
            site: $site,
            server: $server,
            ssh: $ssh,
            releasePath: $paths->releasePath($site, $releaseId),
            sharedPath: $paths->sharedDirectory($site),
            currentPath: $paths->currentPath($site),
            releaseId: $releaseId,
            repositoryCloneUrl: $repositoryCloneUrl,
        );
    }

    public static function forRollback(
        Deployment $deployment,
        Site $site,
        Server $server,
        SSHConnectionInterface $ssh,
    ): self {
        $paths = app(SiteDeployPathResolver::class);
        $releasePath = $deployment->release_path ?? $paths->releasePath($site, 'unknown');

        return new self(
            deployment: $deployment,
            site: $site,
            server: $server,
            ssh: $ssh,
            releasePath: $releasePath,
            sharedPath: $paths->sharedDirectory($site),
            currentPath: $paths->currentPath($site),
            releaseId: basename($releasePath),
            repositoryCloneUrl: null,
        );
    }

    public function log(string $line): void
    {
        $line = \App\Packages\Execution\Support\CredentialRedactor::redact($line);
        $this->logBuffer[] = $line;
        event(new DeploymentLogLine(
            $this->deployment,
            $line,
            $this->currentStepRecord !== null ? (string) $this->currentStepRecord->getKey() : null,
        ));

        if (count($this->logBuffer) >= self::LOG_FLUSH_SIZE) {
            $this->flushLog();
        }
    }

    public function flushLog(): void
    {
        if ($this->currentStepRecord === null || $this->logBuffer === []) {
            $this->logBuffer = [];

            return;
        }

        $chunk = implode("\n", $this->logBuffer)."\n";
        $quoted = DB::connection()->getPdo()->quote($chunk);

        $this->currentStepRecord->newQueryWithoutScopes()
            ->whereKey($this->currentStepRecord->getKey())
            ->update([
                'output' => DB::raw("COALESCE(output, '') || {$quoted}"),
            ]);

        $existing = (string) $this->currentStepRecord->getAttribute('output');
        $this->currentStepRecord->setAttribute('output', $existing.$chunk);
        $this->logBuffer = [];
    }

    public function assertNotCancelled(): void
    {
        if ($this->cancellation === null) {
            return;
        }

        if ($this->cancellation->isRequested((string) $this->deployment->getKey())) {
            $this->ssh->interrupt();
            throw new DeploymentCancelledException();
        }
    }

    public function run(string $command, ?int $timeout = null): SSHResult
    {
        $this->assertNotCancelled();

        $result = $this->ssh->run(
            $command,
            function (string $line): void {
                $this->assertNotCancelled();
                $this->log($line);
            },
            $timeout,
            $this->cancellation === null ? null : $this->assertNotCancelled(...),
        );

        $this->assertNotCancelled();

        if ($result->failed()) {
            $stepName = $this->executingStepName
                ?? $this->currentStepRecord?->name
                ?? 'unknown';

            throw new DeploymentStepFailedException(
                sprintf('[%s] command failed: %s', $stepName, $result->output()),
                $result,
                $stepName,
            );
        }

        return $result;
    }
}
