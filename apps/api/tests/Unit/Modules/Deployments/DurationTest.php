<?php

declare(strict_types=1);

use App\Modules\Commands\Models\Command;
use App\Modules\Deployments\Models\Deployment;

it('counts forward from start to finish', function (string $model): void {
    $record = new $model();
    $record->forceFill(['started_at' => '2026-01-01 10:00:00', 'finished_at' => '2026-01-01 10:01:30']);

    expect($record->duration())->toBe(90.0);
})->with([
    'deployment' => [Deployment::class],
    'command' => [Command::class],
]);
