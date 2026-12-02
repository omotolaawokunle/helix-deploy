<?php

declare(strict_types=1);

namespace App\Modules\Sites\Services;

use App\Modules\Credentials\CredentialVault;
use App\Modules\Servers\Models\Server;
use App\Modules\Sites\Enums\SslStatus;
use App\Modules\Sites\Exceptions\NginxConfigInvalidException;
use App\Modules\Sites\Models\Site;
use App\Packages\SSH\Contracts\SSHConnectionInterface;
use App\Packages\SSH\SSHManager;
use RuntimeException;
use Throwable;

class SiteNginxProvisioner
{
    /** Kept in sites-available, which nginx does not load. */
    private const PREVIOUS_SUFFIX = '.helix-previous';

    /** The site's config with the maintenance rules added. Enabled instead of the original. */
    private const MAINTENANCE_SUFFIX = '.helix-maintenance';

    public function __construct(
        private readonly SSHManager $sshManager,
        private readonly CredentialVault $credentialVault,
        private readonly NginxMaintenanceConfig $maintenanceConfig,
    ) {}

    public function readInstalledConfig(Server $server, Site $site): string
    {
        $config = $this->withConnection($server, fn (SSHConnectionInterface $connection): string => $this->readConfig($connection, $site));

        if (! is_string($config)) {
            throw new RuntimeException('Unable to read the nginx configuration from the server.');
        }

        return $config;
    }

    private function readConfig(SSHConnectionInterface $connection, Site $site): string
    {
        // The deploy user may only run a fixed list of commands with sudo, and cat is not
        // on it. These files are world-readable; sudo is for servers where they are not.
        $result = $connection->run(sprintf(
            'cat %1$s 2>/dev/null || sudo -n cat %1$s',
            escapeshellarg($this->sitesAvailablePath($site->systemName())),
        ));

        if ($result->failed()) {
            throw new RuntimeException('Nginx configuration file was not found on the server.');
        }

        return $result->stdout;
    }

    public function apply(Server $server, Site $site, string $config): void
    {
        $this->withConnection($server, function (SSHConnectionInterface $connection) use ($site, $config): void {
            $availablePath = $this->sitesAvailablePath($site->systemName());
            $enabledPath = $this->sitesEnabledPath($site->systemName());
            $tmpPath = $this->nginxConfigTempPath($site->systemName());

            if (! $connection->upload($config, $tmpPath)) {
                throw new NginxConfigInvalidException($site->domain, 'Failed to upload nginx configuration.');
            }

            $connection->run(sprintf(
                'if [ -e %2$s ]; then sudo cp -p %2$s %1$s || exit 1; else sudo rm -f %1$s; fi;'
                .' sudo cp %3$s %2$s && sudo ln -sfn %2$s %4$s && rm -f %3$s',
                escapeshellarg($availablePath.self::PREVIOUS_SUFFIX),
                escapeshellarg($availablePath),
                escapeshellarg($tmpPath),
                escapeshellarg($enabledPath),
            ))->throw();

            // Changing a site must not quietly reopen it.
            $maintenance = $site->activeMaintenance();

            try {
                if ($maintenance !== null) {
                    $this->enableMaintenanceCopy($connection, $site, $config, $maintenance);
                }

                $this->testAndReload($connection, $site->domain);
            } catch (NginxConfigInvalidException $exception) {
                $this->restorePrevious($connection, $availablePath, $enabledPath);

                if ($maintenance !== null) {
                    $this->enableMaintenanceCopy($connection, $site, $this->readConfig($connection, $site), $maintenance);
                }

                throw $exception;
            }
        });
    }

    /**
     * Also used to change the message while maintenance is on.
     *
     * @param array{message: string, secret: string} $maintenance
     */
    public function startMaintenance(Server $server, Site $site, array $maintenance): void
    {
        $this->withConnection($server, function (SSHConnectionInterface $connection) use ($site, $maintenance): void {
            $config = $this->readConfig($connection, $site);
            $this->assertEnabledByLink($connection, $site);

            try {
                $this->enableMaintenanceCopy($connection, $site, $config, $maintenance);
                $this->testAndReload($connection, $site->domain);
            } catch (Throwable $exception) {
                $active = $site->activeMaintenance();
                $active !== null
                    ? $this->enableMaintenanceCopy($connection, $site, $config, $active)
                    : $this->enableOriginal($connection, $site);

                throw $exception;
            }
        });
    }

    public function stopMaintenance(Server $server, Site $site): void
    {
        $this->withConnection($server, function (SSHConnectionInterface $connection) use ($site): void {
            $copy = $this->sitesAvailablePath($site->systemName()).self::MAINTENANCE_SUFFIX;
            $this->enableOriginal($connection, $site);

            try {
                $this->testAndReload($connection, $site->domain);
            } catch (Throwable $exception) {
                $connection->run(sprintf(
                    'sudo ln -sfn %s %s',
                    escapeshellarg($copy),
                    escapeshellarg($this->sitesEnabledPath($site->systemName())),
                ));

                throw $exception;
            }

            $connection->run('sudo rm -f '.escapeshellarg($copy));
        });
    }

    /**
     * @param array{message: string, secret: string} $maintenance
     */
    private function enableMaintenanceCopy(SSHConnectionInterface $connection, Site $site, string $config, array $maintenance): void
    {
        $copy = $this->sitesAvailablePath($site->systemName()).self::MAINTENANCE_SUFFIX;
        $tmpPath = $this->nginxConfigTempPath($site->systemName());
        $wrapped = $this->maintenanceConfig->wrap(
            $config,
            $maintenance['secret'],
            $maintenance['message'],
            $site->ssl_status === SslStatus::ACTIVE,
        );

        if (! $connection->upload($wrapped, $tmpPath)) {
            throw new NginxConfigInvalidException($site->domain, 'Failed to upload nginx configuration.');
        }

        $connection->run(sprintf(
            'sudo cp %1$s %2$s && sudo ln -sfn %2$s %3$s && rm -f %1$s',
            escapeshellarg($tmpPath),
            escapeshellarg($copy),
            escapeshellarg($this->sitesEnabledPath($site->systemName())),
        ))->throw();
    }

    private function enableOriginal(SSHConnectionInterface $connection, Site $site): void
    {
        $connection->run(sprintf(
            'sudo ln -sfn %s %s',
            escapeshellarg($this->sitesAvailablePath($site->systemName())),
            escapeshellarg($this->sitesEnabledPath($site->systemName())),
        ))->throw();
    }

    /**
     * Switching replaces the entry in sites-enabled. On an adopted server that can be the
     * only copy of the config, so it must be a link to the file we know.
     */
    private function assertEnabledByLink(SSHConnectionInterface $connection, Site $site): void
    {
        $available = $this->sitesAvailablePath($site->systemName());
        $result = $connection->run(sprintf(
            '[ -L %1$s ] && t=$(readlink -f %1$s) && { [ "$t" = "$(readlink -f %2$s)" ] || [ "$t" = "$(readlink -f %3$s)" ]; }',
            escapeshellarg($this->sitesEnabledPath($site->systemName())),
            escapeshellarg($available),
            escapeshellarg($available.self::MAINTENANCE_SUFFIX),
        ));

        if ($result->failed()) {
            throw new RuntimeException(sprintf(
                'Maintenance mode needs %s to be a link to %s, which it is not on this server. Nothing was changed.',
                $this->sitesEnabledPath($site->systemName()),
                $available,
            ));
        }
    }

    /**
     * A broken file left in place would stop nginx from reloading for every site on the
     * server, and from starting after a reboot.
     *
     * No sudo in the check: a refused `sudo test` looks like "no backup", and the site's
     * config would be deleted instead of restored.
     */
    private function restorePrevious(SSHConnectionInterface $connection, string $availablePath, string $enabledPath): void
    {
        $connection->run(sprintf(
            'if [ -f %1$s ]; then sudo cp -p %1$s %2$s; else sudo rm -f %2$s %3$s; fi',
            escapeshellarg($availablePath.self::PREVIOUS_SUFFIX),
            escapeshellarg($availablePath),
            escapeshellarg($enabledPath),
        ));
    }

    public function remove(Server $server, Site $site): void
    {
        $this->withConnection($server, function (SSHConnectionInterface $connection) use ($site): void {
            $availablePath = $this->sitesAvailablePath($site->systemName());
            $enabledPath = $this->sitesEnabledPath($site->systemName());

            $connection->run(sprintf('sudo rm -f %s', escapeshellarg($enabledPath)))->throw();
            $connection->run(sprintf(
                'sudo rm -f %s %s %s',
                escapeshellarg($availablePath),
                escapeshellarg($availablePath.self::PREVIOUS_SUFFIX),
                escapeshellarg($availablePath.self::MAINTENANCE_SUFFIX),
            ))->throw();

            $this->testAndReload($connection, $site->domain);
        });
    }

    public function reload(Server $server): void
    {
        $this->withConnection($server, static function (SSHConnectionInterface $connection): void {
            $connection->run('sudo systemctl reload nginx')->throw();
        });
    }

    public function createWebroot(Server $server, string $domain): void
    {
        $basePath = $this->webrootBase($domain);
        $owner = $this->webrootOwner($server);

        $this->withConnection($server, function (SSHConnectionInterface $connection) use ($basePath, $owner): void {
            $this->ensureBootstrapCurrent($connection, $basePath, $owner);

            $connection->run(sprintf(
                'sudo chown -R %s %s && sudo chmod 755 %s',
                escapeshellarg($owner.':www-data'),
                escapeshellarg($basePath),
                escapeshellarg($basePath),
            ))->throw();
        });
    }

    /**
     * Capistrano webroot is {base}/current/public. Create a bootstrap release and
     * symlink current → it so HTTP-01 SSL can run before the first deploy.
     * current must be a symlink (never a real directory) so activate-release's ln -sfn works.
     */
    public function ensureBootstrapCurrent(SSHConnectionInterface $connection, string $basePath, string $owner = 'deploy'): void
    {
        $base = rtrim($basePath, '/');
        $bootstrap = $base.'/releases/.helix-bootstrap';
        $current = $base.'/current';

        $connection->run(sprintf(
            'sudo mkdir -p %1$s/releases %1$s/shared %2$s/public/.well-known/acme-challenge'
            .' && if [ ! -e %3$s ]; then sudo ln -sfn %2$s %3$s;'
            .' elif [ -d %3$s ] && [ ! -L %3$s ]; then sudo rm -rf %3$s && sudo ln -sfn %2$s %3$s; fi',
            escapeshellarg($base),
            escapeshellarg($bootstrap),
            escapeshellarg($current),
        ))->throw();

        app(SharedStorageBootstrap::class)->ensureReady($connection, $base.'/shared/storage', $owner);
    }

    public function removeWebroot(Server $server, string $domain): void
    {
        $basePath = $this->webrootBase($domain);

        $this->withConnection($server, function (SSHConnectionInterface $connection) use ($basePath): void {
            $connection->run(sprintf('sudo rm -rf %s', escapeshellarg($basePath)))->throw();
        });
    }

    private function withConnection(Server $server, callable $callback): mixed
    {
        $connection = $this->sshManager->connect($server, $this->credentialVault)->connect();

        try {
            return $callback($connection);
        } finally {
            $connection->disconnect();
        }
    }

    private function testAndReload(SSHConnectionInterface $connection, string $domain): void
    {
        $testResult = $connection->run('sudo nginx -t');

        if ($testResult->failed()) {
            throw new NginxConfigInvalidException($domain, $testResult->output());
        }

        $connection->run('sudo systemctl reload nginx')->throw();
    }

    public function rollbackConfig(Server $server, string $domain): void
    {
        $this->withConnection($server, function (SSHConnectionInterface $connection) use ($domain): void {
            $connection->run(sprintf('sudo rm -f %s', escapeshellarg($this->sitesEnabledPath($domain))))->throw();
            $connection->run(sprintf('sudo rm -f %s', escapeshellarg($this->sitesAvailablePath($domain))))->throw();
        });
    }

    private function sitesAvailablePath(string $domain): string
    {
        return '/etc/nginx/sites-available/'.$domain;
    }

    private function sitesEnabledPath(string $domain): string
    {
        return '/etc/nginx/sites-enabled/'.$domain;
    }

    private function nginxConfigTempPath(string $domain): string
    {
        return '/tmp/helix-nginx-'.$domain.'.conf';
    }

    private function webrootBase(string $domain): string
    {
        return '/var/www/'.$domain;
    }

    private function webrootOwner(Server $server): string
    {
        $sshUser = trim((string) $server->ssh_user);

        return $sshUser !== '' ? $sshUser : 'deploy';
    }
}
