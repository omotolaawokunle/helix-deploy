<?php

declare(strict_types=1);

use App\Modules\Deployments\Models\Deployment;
use App\Packages\Execution\Exceptions\DeploymentStepFailedException;
use App\Packages\Execution\Steps\Shared\CloneRepositoryStep;
use App\Packages\Execution\Support\GitCheckout;
use Symfony\Component\Process\Process;

/**
 * Runs the generated commands against a real local repository: whether git accepts them
 * is the point, and a fake connection cannot tell.
 */
function git(string $command, string $cwd): string
{
    $process = Process::fromShellCommandline($command, $cwd, [
        'GIT_AUTHOR_NAME' => 'T', 'GIT_AUTHOR_EMAIL' => 't@example.test',
        'GIT_COMMITTER_NAME' => 'T', 'GIT_COMMITTER_EMAIL' => 't@example.test',
        'GIT_CONFIG_GLOBAL' => '/dev/null',
    ]);

    return trim($process->mustRun()->getOutput());
}

beforeEach(function (): void {
    $this->root = sys_get_temp_dir().'/helix-git-'.bin2hex(random_bytes(6));
    $origin = $this->root.'/origin';
    mkdir($origin, recursive: true);
    mkdir($this->root.'/release');

    git('git init -q -b main && git config uploadpack.allowFilter true && git config uploadpack.allowAnySHA1InWant true', $origin);
    git('echo one > file && git add . && git commit -qm one && git tag -a v1 -m v1', $origin);
    $this->first = git('git rev-parse HEAD', $origin);
    git('echo two > file && git commit -qam two && git branch v1', $origin);
    git('echo gone > file && git commit -qam gone', $origin);
    $this->orphan = git('git rev-parse HEAD', $origin);
    git('git reset -q --hard HEAD~1', $origin);

    $this->checkout = function (array $metadata): string {
        git(GitCheckout::command(
            new Deployment(['metadata' => $metadata]),
            'main',
            'file://'.$this->root.'/origin',
            $this->root.'/release',
        ), $this->root);

        return trim((string) file_get_contents($this->root.'/release/file'));
    };
});

afterEach(fn () => (new Illuminate\Filesystem\Filesystem())->deleteDirectory($this->root));

it('checks out the tip of the branch by default', function (): void {
    expect(($this->checkout)([]))->toBe('two');
});

it('checks out an older commit', function (int $length): void {
    expect(($this->checkout)(['requestedCommit' => substr($this->first, 0, $length)]))->toBe('one');
})->with([7, 40]);

it('checks out a commit that was force-pushed away', function (): void {
    expect(($this->checkout)(['requestedCommit' => $this->orphan]))->toBe('gone');
});

it('checks out a tag even when a branch has the same name', function (): void {
    expect(($this->checkout)(['requestedTag' => 'v1']))->toBe('one');
});

it('recognises commits and tags', function (): void {
    expect(GitCheckout::isCommit('deadbee'))->toBeTrue()
        ->and(GitCheckout::isCommit('deadbe'))->toBeFalse()
        ->and(GitCheckout::isCommit("deadbeef\n"))->toBeFalse()
        ->and(GitCheckout::isCommit('main'))->toBeFalse()
        ->and(GitCheckout::isTag('release/v1.4.0+build-2'))->toBeTrue();

    foreach (['-x', 'a..b', 'a b', 'v1/', 'a@{1}', '$(id)', ''] as $tag) {
        expect(GitCheckout::isTag($tag))->toBeFalse();
    }
});

it('refuses to release a commit other than the one asked for', function (): void {
    [, $server, $site, $deployment] = executionFixture();
    $deployment->forceFill(['metadata' => ['requestedCommit' => 'deadbeef']])->save();
    $ssh = fakeSsh();
    queueSshResponses($ssh, [
        'git clone *' => sshSuccess(),
        'git -C * rev-parse HEAD' => sshSuccess('abc123def'),
    ]);

    expect(fn () => (new CloneRepositoryStep())->run(executionContext($site, $deployment, $server, $ssh)))
        ->toThrow(DeploymentStepFailedException::class, 'Asked for commit deadbeef');
});
