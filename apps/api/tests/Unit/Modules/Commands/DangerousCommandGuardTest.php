<?php

declare(strict_types=1);

use App\Modules\Commands\Enums\CommandWarningType;
use App\Modules\Commands\Exceptions\DangerousCommandException;
use App\Modules\Commands\Services\DangerousCommandGuard;

it('blocks destructive root rm commands', function (): void {
    $guard = new DangerousCommandGuard();

    expect(fn () => $guard->check('rm -rf /'))->toThrow(DangerousCommandException::class);
    expect(fn () => $guard->check('RM -RF /*'))->toThrow(DangerousCommandException::class);
});

it('warns on sudo commands without blocking', function (): void {
    $guard = new DangerousCommandGuard();

    $guard->check('sudo systemctl status nginx');

    expect($guard->warn('sudo systemctl status nginx'))->toBeTrue()
        ->and($guard->warningType('sudo systemctl status nginx'))->toBe(CommandWarningType::SUDO);
});

it('blocks catastrophic commands, including common variants', function (string $command): void {
    expect(fn () => (new DangerousCommandGuard())->check($command))->toThrow(DangerousCommandException::class);
})->with([
    'rm root with trailing args' => 'rm -rf / --no-preserve-root',
    'rm root reordered flags' => 'rm -fr /',
    'rm root split flags' => 'rm -r -f /*',
    'rm root long flag' => 'rm --recursive --force /',
    'rm root after cd' => 'cd /tmp && rm -rf /',
    'rm root via sudo' => 'sudo rm -rf /',
    'rm root then more' => 'rm -rf /; echo done',
    'drop database' => 'mysql -e "DROP DATABASE app"',
    'drop table' => 'psql -c "drop table users"',
    'passwd' => 'passwd deploy',
    'sudo chpasswd' => 'echo deploy:x | sudo chpasswd',
    'usermod password' => 'usermod -p hash deploy',
    'reboot' => 'sudo reboot',
    'systemctl reboot' => 'systemctl reboot',
    'shutdown after command' => 'apt upgrade -y && shutdown -h now',
    'init 0' => 'init 0',
    'dd to disk' => 'dd if=/dev/zero of=/dev/sda bs=1M',
    'mkfs' => 'mkfs.ext4 /dev/sdb1',
    'wipefs' => 'sudo wipefs -a /dev/nvme0n1',
    'overwrite sudoers' => 'echo "x ALL=(ALL) NOPASSWD:ALL" > /etc/sudoers',
    'tee sudoers' => 'echo x | sudo tee -a /etc/sudoers',
    'raw disk write' => 'cat image > /dev/vda',
]);

it('does not block harmless commands that merely mention a dangerous word', function (string $command): void {
    (new DangerousCommandGuard())->check($command);

    expect(true)->toBeTrue();
})->with([
    'read passwd file' => 'cat /etc/passwd',
    'htpasswd' => 'htpasswd -c /etc/nginx/.htpasswd admin',
    'git grep reboot' => 'git log --grep=reboot',
    'word containing halt' => 'ls /var/www/asphalt-app',
    'rm a release dir' => 'rm -rf /var/www/app/releases/old',
    'rm relative' => 'rm -rf ./node_modules',
    'artisan' => 'php artisan queue:restart',
    'supervisor restart' => 'sudo supervisorctl restart all',
    'df on device' => 'df -h /dev/sda1',
    'grep shutdown in logs' => 'grep -i shutdown /var/log/syslog',
]);

it('warns on non root rm -rf without blocking', function (): void {
    $guard = new DangerousCommandGuard();

    $guard->check('rm -rf var/log/tmp');

    expect($guard->warningType('rm -rf var/log/tmp'))->toBe(CommandWarningType::DESTRUCTIVE_RM);
});
