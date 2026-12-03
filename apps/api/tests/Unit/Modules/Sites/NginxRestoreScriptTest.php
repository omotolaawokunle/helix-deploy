<?php

declare(strict_types=1);

use App\Modules\Servers\Models\Server;
use App\Modules\Sites\Exceptions\NginxConfigInvalidException;
use App\Modules\Sites\Models\Site;
use App\Modules\Sites\Services\SiteNginxProvisioner;
use App\Packages\Connections\ServerConnectionManager;
use Tests\Support\SSH\RestrictedSudoConnection;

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
    test()->mock(ServerConnectionManager::class)->shouldReceive('connect')->andReturn($connection);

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
