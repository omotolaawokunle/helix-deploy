<?php

declare(strict_types=1);

namespace App\Packages\Provisioning\Scripts;

use App\Modules\Servers\Models\Server;
use App\Packages\SSH\Contracts\SSHConnectionInterface;

/**
 * There is no version to choose: Go downloads another one by itself when a site's go.mod
 * asks for it.
 */
class InstallGo extends BaseProvisioningScript
{
    public function name(): string
    {
        return 'go';
    }

    public function description(): string
    {
        return 'Installs the latest Go from go.dev.';
    }

    public function estimatedMinutes(): int
    {
        return 2;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function handle(SSHConnectionInterface $ssh, Server $server, array $options = []): void
    {
        $this->prepare($options);

        if ($this->commandExists($ssh, 'go')) {
            $this->logInfo($options, 'go already installed — skipping installation');

            return;
        }

        $this->runStep($ssh, $this->apt('apt-get update -y'), 'apt-update');
        $this->runStep($ssh, $this->apt('apt-get install -y ca-certificates curl git tar'), 'install-go-prereqs');
        $this->runStep(
            $ssh,
            <<<'SHELL'
set -e
case $(uname -m) in
  x86_64) arch=amd64 ;;
  aarch64 | arm64) arch=arm64 ;;
  *) echo "Go cannot be installed on $(uname -m)."; exit 1 ;;
esac
version=$(curl -fsSL 'https://go.dev/VERSION?m=text' | head -n 1)
dir=$(mktemp -d)
trap 'rm -rf "$dir"' EXIT
echo "Downloading $version"
curl -fsSL -o "$dir/go.tar.gz" "https://dl.google.com/go/$version.linux-$arch.tar.gz"
sum=$(curl -fsSL "https://dl.google.com/go/$version.linux-$arch.tar.gz.sha256")
echo "$sum  $dir/go.tar.gz" | sha256sum -c -
rm -rf /usr/local/go
tar -C /usr/local -xzf "$dir/go.tar.gz"
ln -sfn /usr/local/go/bin/go /usr/local/bin/go
ln -sfn /usr/local/go/bin/gofmt /usr/local/bin/gofmt
go version
SHELL,
            'install-go',
        );
    }
}
