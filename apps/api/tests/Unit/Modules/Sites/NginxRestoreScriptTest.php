<?php

declare(strict_types=1);

use App\Modules\Servers\Models\Server;
use App\Modules\Sites\Exceptions\NginxConfigInvalidException;
use App\Modules\Sites\Models\Site;
use App\Modules\Sites\Services\SiteNginxProvisioner;
use App\Packages\SSH\Contracts\SSHConnectionInterface;
use App\Packages\SSH\SSHManager;
use App\Packages\SSH\SSHResult;
use Symfony\Component\Process\Process;

/**
 * Runs the real shell commands in a temporary directory as a user whose sudo only allows
 * what CreateDeployUser grants. `sudo` is a shell function inside each command.
 */
final class RestrictedSudoConnection implements SSHConnectionInterface
{
    public bool $nginxAccepts = true;

    public int $reloads = 0;

    public function __construct(public readonly string $root)
    {
        mkdir($root.'/etc/nginx/sites-available', recursive: true);
        mkdir($root.'/etc/nginx/sites-enabled');
        mkdir($root.'/tmp');
    }

    public function connect(): static
    {
        return $this;
    }

    public function run(string $command, ?callable $lineCallback = null, ?int $timeout = null): SSHResult
    {
        if ($command === 'sudo nginx -t') {
            return new SSHResult($command, $this->nginxAccepts ? 0 : 1, '', $this->nginxAccepts ? '' : 'nginx: [emerg] broken', 0.0);
        }

        if ($command === 'sudo systemctl reload nginx') {
            $this->reloads++;

            return new SSHResult($command, 0, '', '', 0.0);
        }

        $prelude = 'sudo() { [ "$1" = -n ] && shift; case "$1" in mkdir|chown|chmod|ln|rm|cp) "$@" ;; *) echo "sudo: a password is required" >&2; return 1 ;; esac; }; ';
        $process = Process::fromShellCommandline($prelude.strtr($command, [
            "'/etc/nginx/" => "'{$this->root}/etc/nginx/",
            "'/tmp/" => "'{$this->root}/tmp/",
        ]));
        $process->run();

        return new SSHResult($command, (int) $process->getExitCode(), $process->getOutput(), $process->getErrorOutput(), 0.0);
    }

    public function upload(string $content, string $remotePath): bool
    {
        return file_put_contents($this->root.$remotePath, $content) !== false;
    }

    public function live(string $name): ?string
    {
        $path = $this->root.'/etc/nginx/sites-enabled/'.$name;

        return is_file($path) ? (string) file_get_contents($path) : null;
    }

    public function interrupt(): void
    {
    }

    public function disconnect(): void
    {
    }

    public function isConnected(): bool
    {
        return true;
    }
}

afterEach(function (): void {
    (new Illuminate\Filesystem\Filesystem())->deleteDirectory($this->nginxRoot);
});

/**
 * @return array{0: RestrictedSudoConnection, 1: SiteNginxProvisioner, 2: Server, 3: Site}
 */
function restrictedNginx(): array
{
    $connection = new RestrictedSudoConnection(sys_get_temp_dir().'/helix-nginx-'.bin2hex(random_bytes(5)));
    test()->nginxRoot = $connection->root;
    test()->mock(SSHManager::class)->shouldReceive('connect')->andReturn($connection);

    return [$connection, app(SiteNginxProvisioner::class), new Server(), new Site(['domain' => 'app.test'])];
}

it('puts the working config back with the rights the deploy user has', function (): void {
    [$connection, $nginx, $server, $site] = restrictedNginx();
    $nginx->apply($server, $site, 'good');

    $connection->nginxAccepts = false;
    expect(fn () => $nginx->apply($server, $site, 'broken'))->toThrow(NginxConfigInvalidException::class)
        ->and($connection->live('app.test'))->toBe('good')
        ->and($nginx->readInstalledConfig($server, $site))->toBe('good')
        ->and($connection->reloads)->toBe(1);
});

it('removes a rejected config of a site that had none', function (): void {
    [$connection, $nginx, $server, $site] = restrictedNginx();
    $connection->nginxAccepts = false;

    expect(fn () => $nginx->apply($server, $site, 'broken'))->toThrow(NginxConfigInvalidException::class)
        ->and($connection->live('app.test'))->toBeNull()
        ->and(glob($connection->root.'/etc/nginx/*/*'))->toBe([]);
});
