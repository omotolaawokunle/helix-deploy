<?php

declare(strict_types=1);

use App\Packages\SSH\FakeSSHConnection;
use App\Packages\SSH\SSHResult;
use App\Modules\Sites\Services\SharedStorageBootstrap;
use Illuminate\Filesystem\Filesystem;
use Tests\Support\SSH\RestrictedSudoConnection;

it('creates laravel storage skeleton with group-writable permissions', function (): void {
    $ssh = (new FakeSSHConnection())->connect();
    $ssh->addResponse('sudo mkdir -p *', new SSHResult('mkdir', 0, '', '', 0.01));
    $ssh->addResponse('sudo chown -R *', new SSHResult('chown', 0, '', '', 0.01));

    app(SharedStorageBootstrap::class)->ensureReady(
        $ssh,
        '/var/www/app.example.test/shared/storage',
        'deploy',
    );

    $ssh->assertCommandExecuted('sudo mkdir -p */shared/storage/app/public*');
    $ssh->assertCommandExecuted('*shared/storage/logs*');
    $ssh->assertCommandExecuted('*chown -R *deploy:www-data*shared/storage*');
    $ssh->assertCommandExecuted('*chmod g+s*');
});

it('needs only the rights the deploy user has', function (): void {
    $connection = new RestrictedSudoConnection(sys_get_temp_dir().'/helix-storage-'.bin2hex(random_bytes(5)));

    try {
        app(SharedStorageBootstrap::class)->ensureReady($connection, '/var/www/app.test/shared/storage', 'deploy');

        // New files get the group of the directory, so that PHP and the deploy user can share them.
        expect(fileperms($connection->root.'/var/www/app.test/shared/storage/logs') & 02070)->toBe(02070);
    } finally {
        (new Filesystem)->deleteDirectory($connection->root);
    }
});
