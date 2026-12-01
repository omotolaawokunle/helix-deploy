<?php

declare(strict_types=1);

use App\Modules\Deployments\Jobs\RunBuildJob;
use App\Modules\Deployments\Jobs\RunDeploymentJob;
use Symfony\Component\Finder\Finder;

/**
 * If a job can outlive the connection's retry_after, a second worker picks it up while
 * it is still running, and with tries=1 that pickup fails it mid-run.
 */
it('keeps retry_after longer than every queued job timeout', function (string $connection): void {
    $retryAfter = (int) config("queue.connections.{$connection}.retry_after");

    $timeouts = [
        RunDeploymentJob::class => (new RunDeploymentJob('00000000-0000-0000-0000-000000000000', null))->timeout,
        RunBuildJob::class => (new RunBuildJob('00000000-0000-0000-0000-000000000000', null))->timeout,
    ];

    $files = Finder::create()->files()->in(app_path('Modules'))->path('/\/Jobs\//')->name('*.php');

    foreach ($files as $file) {
        $class = 'App\\Modules\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());

        if (! class_exists($class) || isset($timeouts[$class])) {
            continue;
        }

        $reflection = new ReflectionClass($class);

        if (! $reflection->hasProperty('timeout')) {
            continue;
        }

        $property = $reflection->getProperty('timeout');

        if ($property->hasDefaultValue() && is_int($property->getDefaultValue())) {
            $timeouts[$class] = $property->getDefaultValue();
        }
    }

    expect($timeouts)->not->toBeEmpty();

    foreach ($timeouts as $class => $timeout) {
        expect($timeout)->toBeLessThan($retryAfter, "{$class} timeout {$timeout}s >= {$connection} retry_after {$retryAfter}s");
    }
})->with(['redis', 'database']);
