<?php

declare(strict_types=1);

use App\Packages\SSH\StoppableCommand;

it('knows the process of the command and keeps it out of the output', function (): void {
    $command = new StoppableCommand('echo hello; exit 3');
    exec('sh -c '.escapeshellarg($command->script()), $lines, $exitCode);

    expect($exitCode)->toBe(3)
        ->and($lines)->toHaveCount(2)
        ->and($command->takes($lines[1]))->toBeFalse()
        ->and($command->stopScript())->toBeNull()
        ->and($command->takes($lines[0]))->toBeTrue()
        ->and($command->withoutMarker(implode("\n", $lines)))->toBe('hello');

    $processId = (int) substr($lines[0], strrpos($lines[0], ':') + 1);
    expect($command->stopScript())->toStartWith("kill -TERM -- -{$processId} ")->toEndWith("kill -KILL -- -{$processId}");
});

it('never stops every process', function (string $processId): void {
    $command = new StoppableCommand('true');
    $marker = substr(explode('$$', $command->script())[0], strlen('echo '));

    $command->takes($marker.$processId);

    expect($command->stopScript())->toBeNull();
})->with(['0', '1']);
