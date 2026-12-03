<?php

declare(strict_types=1);

namespace Tests\Support\SSH;

use App\Packages\SSH\Contracts\SSHConnectionInterface;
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

    public function run(string $command, ?callable $lineCallback = null, ?int $timeout = null, ?callable $onWait = null): SSHResult
    {
        if ($command === 'sudo nginx -t') {
            return new SSHResult($command, $this->nginxAccepts ? 0 : 1, '', $this->nginxAccepts ? '' : 'nginx: [emerg] broken', 0.0);
        }

        if ($command === 'sudo systemctl reload nginx') {
            $this->reloads++;

            return new SSHResult($command, 0, '', '', 0.0);
        }

        // `find -exec` needs a program, and a function is not one.
        $command = str_replace('-exec sudo chmod ', '-exec chmod ', $command);
        $prelude = 'sudo() { [ "$1" = -n ] && shift; case "$1" in mkdir|chown|chmod|ln|rm|cp) "$@" ;; *) echo "sudo: a password is required" >&2; return 1 ;; esac; }; ';
        $process = Process::fromShellCommandline($prelude.strtr($command, [
            "'/etc/nginx/" => "'{$this->root}/etc/nginx/",
            "'/tmp/" => "'{$this->root}/tmp/",
            "'/var/www/" => "'{$this->root}/var/www/",
            "'/var/log/" => "'{$this->root}/var/log/",
            // Only root can give files away, and the user may not exist here.
            'sudo chown ' => 'true ',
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
        // PHP remembers where a symlink pointed.
        clearstatcache(true);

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
