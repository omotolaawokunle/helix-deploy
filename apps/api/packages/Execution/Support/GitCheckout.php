<?php

declare(strict_types=1);

namespace App\Packages\Execution\Support;

use App\Modules\Deployments\Models\Deployment;
use App\Packages\Execution\Exceptions\DeploymentStepFailedException;
use App\Packages\SSH\SSHResult;

/**
 * Builds the shell command that puts the requested code in an empty directory: the tip
 * of a branch, or the exact commit or tag a deployment was asked for.
 */
final class GitCheckout
{
    private const COMMIT = '/^[0-9a-f]{7,40}$/iD';

    private const TAG = '/^(?!.*(?:\.\.|\/\/|@\{))[A-Za-z0-9_][\w.\/+@-]*(?<![.\/])$/D';

    public static function isCommit(string $value): bool
    {
        return preg_match(self::COMMIT, $value) === 1;
    }

    public static function isTag(string $value): bool
    {
        return strlen($value) <= 255 && preg_match(self::TAG, $value) === 1;
    }

    public static function command(Deployment $deployment, string $branch, string $url, string $path): string
    {
        $url = escapeshellarg($url);
        $path = escapeshellarg($path);
        $commit = $deployment->requestedCommit();
        $tag = $deployment->requestedTag();

        if ($commit !== null) {
            $commit = escapeshellarg($commit);

            // Finding any commit, or a shortened hash, needs the history; blob:none leaves
            // out the file contents of other commits. The fetch covers a commit that is no
            // longer on a branch, for example after a force push.
            return "git clone --filter=blob:none --no-checkout {$url} {$path}"
                ." && (git -C {$path} cat-file -e {$commit}'^{commit}' 2>/dev/null || git -C {$path} fetch origin {$commit})"
                ." && git -C {$path} checkout -q --detach {$commit}";
        }

        if ($tag !== null) {
            // `clone --branch` would pick a branch of the same name over the tag.
            $ref = escapeshellarg('refs/tags/'.$tag);

            return "git init -q {$path}"
                ." && git -C {$path} remote add origin {$url}"
                ." && git -C {$path} fetch --depth=1 origin {$ref}"
                ." && git -C {$path} checkout -q --detach FETCH_HEAD";
        }

        return sprintf('git clone --depth=1 --branch=%s %s %s', escapeshellarg($branch), $url, $path);
    }

    /**
     * A tag can be named like a shortened hash, and git prefers the tag. Never release
     * code other than the commit that was asked for.
     */
    public static function assertRequestedCommit(Deployment $deployment, string $actual, SSHResult $result, string $step): void
    {
        $commit = $deployment->requestedCommit();

        if ($commit === null || str_starts_with(strtolower($actual), strtolower($commit))) {
            return;
        }

        throw new DeploymentStepFailedException(
            sprintf('Asked for commit %s but the repository returned %s.', $commit, $actual),
            $result,
            $step,
        );
    }
}
