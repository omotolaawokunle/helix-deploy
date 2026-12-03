<?php

declare(strict_types=1);

namespace App\Modules\Sites\Services;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Integrations\Enums\DnsProvider;
use App\Modules\Integrations\Services\DnsProviderRegistry;
use App\Modules\Servers\Models\Server;
use App\Modules\Sites\Contracts\NginxConfigGeneratorInterface;
use App\Modules\Sites\Contracts\SiteSslCertificateInspectorInterface;
use App\Modules\Sites\Contracts\SiteSslProvisionerInterface;
use App\Modules\Integrations\Events\SiteDnsSslStatusChanged;
use App\Modules\Sites\Enums\Runtime;
use App\Modules\Sites\Enums\SslChallenge;
use App\Modules\Sites\Enums\SslProvider;
use App\Modules\Sites\Enums\SslStatus;
use App\Modules\Sites\Exceptions\SiteSslException;
use App\Modules\Sites\Models\Site;
use App\Packages\Connections\ServerConnectionManager;
use App\Packages\SSH\Contracts\SSHConnectionInterface;
use App\Packages\SSH\Exceptions\SSHTimeoutException;
use Illuminate\Support\Str;

final class SiteSslProvisioner implements SiteSslProvisionerInterface
{
    private const CERTBOT_TIMEOUT_SECONDS = 300;

    /**
     * Only runs when certbot got a new certificate. Nothing else reloads nginx, which would
     * keep the old one until it expired. certbot remembers this for the timer that its
     * package installs.
     */
    private const RELOAD_NGINX = "--deploy-hook 'systemctl reload nginx'";

    public function __construct(
        private readonly ServerConnectionManager $connections,
        private readonly NginxConfigGeneratorInterface $nginxConfigGenerator,
        private readonly SiteNginxProvisioner $siteNginxProvisioner,
        private readonly DnsProviderRegistry $dnsProviderRegistry,
        private readonly SiteSslCertificateInspectorInterface $certificateInspector,
        private readonly SiteDeployPathResolver $pathResolver,
    ) {
    }

    public function issue(Site $site): void
    {
        if (! $site->enable_ssl) {
            return;
        }

        $server = $site->server;

        if ($server === null) {
            $this->markFailed($site, 'Server is not available for SSL issuance.');

            return;
        }

        $challenge = $this->resolveChallenge($site);
        $replacesWorkingCertificate = $site->ssl_status === SslStatus::ACTIVE;

        try {
            if ($challenge === SslChallenge::HTTP_01 && ! $replacesWorkingCertificate) {
                $this->letChallengesThrough($server, $site);
            }

            $this->withConnection($server, function (SSHConnectionInterface $connection) use ($site, $challenge): void {
                $this->ensureCertbotInstalled($connection);

                if ($challenge === SslChallenge::DNS_01) {
                    $this->issueViaDns01($connection, $site);
                } else {
                    $this->issueViaWebroot($connection, $site);
                }
            });

            $site->forceFill([
                'ssl_status' => SslStatus::ACTIVE->value,
                'ssl_provider' => SslProvider::LETSENCRYPT->value,
                'ssl_challenge' => $challenge->value,
                'ssl_error' => null,
            ])->save();

            event(new SiteDnsSslStatusChanged($site->refresh()));

            if ($replacesWorkingCertificate) {
                $this->siteNginxProvisioner->reload($server);
            } else {
                $config = $this->nginxConfigGenerator->generate($site->refresh());
                $this->siteNginxProvisioner->apply($server, $site, $config);
            }

            $this->refreshCertificateExpiry($site, $server);

            AuditLog::record(
                operation: 'site.ssl_certificate.issued',
                resource: $site,
                afterState: [
                    'domain' => $site->domain,
                    'challenge' => $challenge->value,
                    'provider' => SslProvider::LETSENCRYPT->value,
                ],
            );
        } catch (\Throwable $exception) {
            $replacesWorkingCertificate
                ? $this->keepActiveWithError($site, $exception->getMessage())
                : $this->markFailed($site, $exception->getMessage());

            AuditLog::record(
                operation: 'site.ssl_certificate.failed',
                resource: $site,
                afterState: [
                    'domain' => $site->domain,
                    'message' => $exception->getMessage(),
                ],
            );
        }
    }

    public function revoke(Site $site): void
    {
        if ($site->ssl_status !== SslStatus::ACTIVE && $site->ssl_status !== SslStatus::FAILED) {
            return;
        }

        $server = $site->server;

        if ($server === null) {
            return;
        }

        $this->withConnection($server, function (SSHConnectionInterface $connection) use ($site): void {
            $connection->run(sprintf(
                'sudo certbot delete --cert-name %s --non-interactive 2>/dev/null || true',
                escapeshellarg($site->systemName()),
            ));
        });
    }

    public function renew(Site $site, bool $force = false): void
    {
        if ($site->ssl_status !== SslStatus::ACTIVE) {
            return;
        }

        $server = $site->server;

        if ($server === null) {
            return;
        }

        $previousExpiry = $site->ssl_expires_at?->toIso8601String();

        $this->withConnection($server, function (SSHConnectionInterface $connection) use ($site, $force): void {
            $this->ensureCertbotInstalled($connection);

            // certbot does not have the DNS provider's token any more, so `renew` would fail.
            if ($this->resolveChallenge($site) === SslChallenge::DNS_01) {
                $this->issueViaDns01($connection, $site, $force ? '--force-renewal' : '--keep-until-expiring');
                $this->persistCertificateExpiry($site, $connection);

                return;
            }

            // Without a terminal `renew` first sleeps for up to 8 minutes, to spread the load
            // of cron jobs. Our own jobs are staggered already.
            $this->runCertbot($connection, sprintf(
                'sudo certbot renew --cert-name %s --non-interactive --no-random-sleep-on-renew%s %s',
                escapeshellarg($site->systemName()),
                $force ? ' --force-renewal' : '',
                self::RELOAD_NGINX,
            ));

            $this->persistCertificateExpiry($site, $connection);
        });

        AuditLog::record(
            operation: 'site.ssl_certificate.renewed',
            resource: $site,
            beforeState: ['expiresAt' => $previousExpiry],
            afterState: [
                'domain' => $site->domain,
                'expiresAt' => $site->refresh()->ssl_expires_at?->toIso8601String(),
                'forced' => $force,
            ],
        );
    }

    /**
     * Sites that pass every request to an app were once set up without this exception. The
     * app would get Let's Encrypt's request and not know the answer.
     */
    private function letChallengesThrough(Server $server, Site $site): void
    {
        if (in_array($site->runtime, [Runtime::PHP, Runtime::STATIC], true)
            || str_contains($this->siteNginxProvisioner->readInstalledConfig($server, $site), '/.well-known/acme-challenge/')) {
            return;
        }

        $this->siteNginxProvisioner->apply($server, $site, $this->nginxConfigGenerator->generate($site));
    }

    private function issueViaWebroot(SSHConnectionInterface $connection, Site $site): void
    {
        $this->siteNginxProvisioner->ensureBootstrapCurrent(
            $connection,
            $this->pathResolver->deployBase($site),
        );

        $connection->run(sprintf(
            'sudo mkdir -p %s/.well-known/acme-challenge',
            escapeshellarg($this->pathResolver->webrootPath($site)),
        ))->throw();

        $this->runCertbot($connection, $this->buildCertbotWebrootCommand($site));
    }

    private function issueViaDns01(SSHConnectionInterface $connection, Site $site, string $options = ''): void
    {
        $provider = $this->resolveDnsProviderForSsl($site);

        match ($provider) {
            DnsProvider::CLOUDFLARE => $this->issueViaDnsCloudflare($connection, $site, $provider, $options),
            DnsProvider::DIGITALOCEAN => $this->issueViaDnsDigitalOcean($connection, $site, $provider, $options),
        };
    }

    private function issueViaDnsCloudflare(
        SSHConnectionInterface $connection,
        Site $site,
        DnsProvider $provider,
        string $options,
    ): void {
        $this->issueViaDnsPlugin(
            connection: $connection,
            site: $site,
            provider: $provider,
            credentialsPathPrefix: 'helix-cf-',
            credentialsContent: fn (string $token): string => 'dns_cloudflare_api_token = '.$token,
            certbotCommandBuilder: fn (Site $siteModel, string $credentialsPath): string => rtrim($this->buildCertbotDnsCloudflareCommand($siteModel, $credentialsPath).' '.$options),
        );
    }

    private function issueViaDnsDigitalOcean(
        SSHConnectionInterface $connection,
        Site $site,
        DnsProvider $provider,
        string $options,
    ): void {
        $this->issueViaDnsPlugin(
            connection: $connection,
            site: $site,
            provider: $provider,
            credentialsPathPrefix: 'helix-do-',
            credentialsContent: fn (string $token): string => 'dns_digitalocean_token = '.$token,
            certbotCommandBuilder: fn (Site $siteModel, string $credentialsPath): string => rtrim($this->buildCertbotDnsDigitalOceanCommand($siteModel, $credentialsPath).' '.$options),
        );
    }

    /**
     * @param callable(string): string $credentialsContent
     * @param callable(Site, string): string $certbotCommandBuilder
     */
    private function issueViaDnsPlugin(
        SSHConnectionInterface $connection,
        Site $site,
        DnsProvider $provider,
        string $credentialsPathPrefix,
        callable $credentialsContent,
        callable $certbotCommandBuilder,
    ): void {
        $organization = $site->organization;
        abort_if($organization === null, 404);

        if (! $this->dnsProviderRegistry->isConnected($organization, $provider)) {
            throw new SiteSslException(sprintf(
                '%s must be connected to use DNS-01 validation.',
                $provider->label(),
            ));
        }

        $token = $this->dnsProviderRegistry->getCredential($organization, $provider);
        $credentialsPath = '/tmp/'.$credentialsPathPrefix.Str::uuid()->toString().'.ini';

        try {
            if (! $connection->upload($credentialsContent($token), $credentialsPath)) {
                throw new SiteSslException(sprintf(
                    'Failed to upload %s credentials for certbot.',
                    $provider->label(),
                ));
            }

            $connection->run(sprintf('chmod 600 %s', escapeshellarg($credentialsPath)))->throw();
            $this->runCertbot($connection, $certbotCommandBuilder($site, $credentialsPath));
        } finally {
            sodium_memzero($token);
            $connection->run(sprintf('rm -f %s', escapeshellarg($credentialsPath)));
        }
    }

    private function buildCertbotDnsDigitalOceanCommand(Site $site, string $credentialsPath): string
    {
        $domains = $this->domainFlags($site);

        return sprintf(
            'sudo certbot certonly --dns-digitalocean --dns-digitalocean-credentials %s %s --non-interactive --agree-tos --email %s --no-eff-email',
            escapeshellarg($credentialsPath),
            $domains,
            escapeshellarg($this->certificateEmail($site)),
        );
    }

    private function resolveDnsProviderForSsl(Site $site): DnsProvider
    {
        $provider = $site->dns_provider;

        if ($provider instanceof DnsProvider) {
            return $provider;
        }

        if (is_string($provider) && $provider !== '') {
            $resolved = DnsProvider::tryFrom($provider);

            if ($resolved !== null) {
                return $resolved;
            }
        }

        $projectDnsZone = $site->projectDnsZone;

        if ($projectDnsZone !== null) {
            $zoneProvider = $projectDnsZone->dns_provider;

            if ($zoneProvider instanceof DnsProvider) {
                return $zoneProvider;
            }

            if (is_string($zoneProvider) && $zoneProvider !== '') {
                $resolved = DnsProvider::tryFrom($zoneProvider);

                if ($resolved !== null) {
                    return $resolved;
                }
            }
        }

        throw new SiteSslException(
            'DNS-01 validation requires a DNS provider. Enable auto-create DNS or select a project DNS zone.',
        );
    }

    private function buildCertbotWebrootCommand(Site $site): string
    {
        $domains = $this->domainFlags($site);

        return sprintf(
            'sudo certbot certonly --webroot -w %s %s --non-interactive --agree-tos --email %s --no-eff-email',
            escapeshellarg($site->webroot),
            $domains,
            escapeshellarg($this->certificateEmail($site)),
        );
    }

    private function buildCertbotDnsCloudflareCommand(Site $site, string $credentialsPath): string
    {
        $domains = $this->domainFlags($site);

        return sprintf(
            'sudo certbot certonly --dns-cloudflare --dns-cloudflare-credentials %s %s --non-interactive --agree-tos --email %s --no-eff-email',
            escapeshellarg($credentialsPath),
            $domains,
            escapeshellarg($this->certificateEmail($site)),
        );
    }

    /**
     * The certificate keeps its name when the domains on it change, so nginx's paths stay
     * valid and certbot replaces it instead of adding a second one.
     */
    private function domainFlags(Site $site): string
    {
        return implode(' ', [
            '--cert-name '.escapeshellarg($site->systemName()),
            '--renew-with-new-domains',
            self::RELOAD_NGINX,
            ...array_map(static fn (string $name): string => '-d '.escapeshellarg($name), $site->hostnames()),
        ]);
    }

    private function certificateEmail(Site $site): string
    {
        return 'ssl@'.$site->domain;
    }

    private function resolveChallenge(Site $site): SslChallenge
    {
        $stored = $site->ssl_challenge;

        if ($stored instanceof SslChallenge) {
            return $stored;
        }

        if (is_string($stored) && $stored !== '') {
            $challenge = SslChallenge::tryFrom($stored);

            if ($challenge !== null) {
                return $challenge;
            }
        }

        return SslChallenge::HTTP_01;
    }

    /**
     * The old certificate still works for the names it has; marking SSL failed would take
     * HTTPS away from them the next time the nginx config is generated.
     */
    private function keepActiveWithError(Site $site, string $message): void
    {
        $site->forceFill([
            'ssl_error' => 'The certificate could not be updated for the current domains. '
                .'Check that each of them points to this server, then retry. '.mb_substr($message, 0, 900),
        ])->save();

        event(new SiteDnsSslStatusChanged($site->refresh()));
    }

    private function markFailed(Site $site, string $message): void
    {
        $site->forceFill([
            'ssl_status' => SslStatus::FAILED->value,
            'ssl_error' => $message,
        ])->save();

        event(new SiteDnsSslStatusChanged($site->refresh()));
    }

    /**
     * Talking to Let's Encrypt takes longer than the 30 second default for SSH commands,
     * which would cut certbot off and leave it running on the server.
     */
    private function runCertbot(SSHConnectionInterface $connection, string $command): void
    {
        try {
            $result = $connection->run($command, null, self::CERTBOT_TIMEOUT_SECONDS);
        } catch (SSHTimeoutException) {
            throw new SiteSslException(sprintf(
                'certbot did not finish within %d minutes.',
                intdiv(self::CERTBOT_TIMEOUT_SECONDS, 60),
            ));
        }

        if ($result->failed()) {
            // certbot explains itself on both streams; the end of it is the useful part.
            $output = trim($result->stdout."\n".$result->stderr);

            throw new SiteSslException($output !== ''
                ? mb_substr($output, -800)
                : sprintf('certbot failed with exit code %d.', $result->exitCode));
        }
    }

    private function ensureCertbotInstalled(SSHConnectionInterface $connection): void
    {
        $result = $connection->run('command -v certbot >/dev/null 2>&1 && echo yes || echo no');

        if (trim($result->stdout) !== 'yes') {
            throw new SiteSslException(
                'Certbot is not installed on this server. Add the certbot provisioning script or install certbot manually.',
            );
        }
    }

    private function withConnection(Server $server, callable $callback): void
    {
        $connection = $this->connections->connect($server)->connect();

        try {
            $callback($connection);
        } finally {
            $connection->disconnect();
        }
    }

    private function refreshCertificateExpiry(Site $site, Server $server): void
    {
        $this->withConnection($server, function (SSHConnectionInterface $connection) use ($site): void {
            $this->persistCertificateExpiry($site, $connection);
        });
    }

    private function persistCertificateExpiry(Site $site, SSHConnectionInterface $connection): void
    {
        $expiresAt = $this->certificateInspector->inspect($site, $connection);

        $site->forceFill([
            'ssl_expires_at' => $expiresAt,
            'ssl_checked_at' => now(),
        ])->save();
    }
}
