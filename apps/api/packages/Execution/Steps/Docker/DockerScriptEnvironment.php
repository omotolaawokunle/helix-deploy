<?php

declare(strict_types=1);

namespace App\Packages\Execution\Steps\Docker;

use App\Modules\Sites\Enums\DeployMode;
use App\Modules\Sites\Enums\Runtime;
use App\Packages\Execution\DeploymentContext;

/**
 * Gives pre- and post-deploy scripts of a Docker site what they need to reach its stack, e.g.
 * `docker compose -p "$HELIX_COMPOSE_PROJECT" -f "$HELIX_COMPOSE_FILE" run --rm web php artisan migrate --force`.
 */
final class DockerScriptEnvironment
{
    public static function appliesTo(DeploymentContext $ctx): bool
    {
        return $ctx->site->runtime === Runtime::DOCKER || $ctx->site->deploy_mode === DeployMode::DOCKER;
    }

    /**
     * An `export ... && ` prefix for Docker sites, an empty string for other sites.
     */
    public static function exportPrefix(DeploymentContext $ctx): string
    {
        if (! self::appliesTo($ctx)) {
            return '';
        }

        return 'export HELIX_COMPOSE_PROJECT='.escapeshellarg($ctx->site->resolvedComposeProjectName())
            .' HELIX_COMPOSE_FILE='.escapeshellarg(DockerComposePath::resolveOrDefault($ctx))
            .' && ';
    }
}
