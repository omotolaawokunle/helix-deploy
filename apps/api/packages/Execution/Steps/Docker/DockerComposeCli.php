<?php

declare(strict_types=1);

namespace App\Packages\Execution\Steps\Docker;

/**
 * Builds a shell snippet that prefers Compose V2 (`docker compose`) and falls
 * back to Compose V1 (`docker-compose`) on hosts that only have the hyphenated binary.
 *
 * Also ensures a `.env` exists next to the compose file — Compose fails hard when
 * services declare `env_file: .env` but the file is missing from a fresh release.
 *
 * A stable `-p` project name keeps redeploys on the same stack (containers/volumes)
 * instead of creating a competing project from the release directory name.
 */
final class DockerComposeCli
{
    public static function command(
        string $composeFile,
        string $subcommand,
        ?string $preferredEnvFile = null,
        ?string $projectName = null,
    ): string {
        return self::prepareEnv($composeFile, $preferredEnvFile)
            .self::runCompose($composeFile, $subcommand, $projectName);
    }

    /**
     * Recovery attempts after the first failed `up -d` on Compose V1.
     */
    public const V1_MAX_RECOVERY_ATTEMPTS = 3;

    /**
     * Starts the stack without removing anything.
     *
     * Compose V2: a plain `up -d --remove-orphans`.
     *
     * Compose V1 only: docker-compose 1.29 crashes with KeyError: 'ContainerConfig' when it
     * recreates a container whose image was built by BuildKit (compose/service.py:
     * recreate_container -> create_container -> merge_volume_bindings ->
     * get_container_data_volumes reads image_config['ContainerConfig']). By then the old
     * container is stopped and renamed to `<short id>_<name>`, and it is never removed.
     * Recovery: stop and remove only the services that compose was recreating (with
     * `docker-compose stop`, so stop_grace_period is honoured), remove the renamed
     * leftovers of this project, then `up -d` again. The new containers are created
     * without a previous container, so compose does not read ContainerConfig.
     */
    public static function upCommand(
        string $composeFile,
        ?string $preferredEnvFile = null,
        ?string $projectName = null,
    ): string {
        $file = escapeshellarg($composeFile);
        $composeDir = escapeshellarg(dirname($composeFile));
        $projectFlag = self::projectFlag($projectName);
        $project = is_string($projectName) ? trim($projectName) : '';

        return self::prepareEnv($composeFile, $preferredEnvFile)
            .'cd '.$composeDir.' && '
            .'if docker compose version >/dev/null 2>&1; then'
            .' docker compose'.$projectFlag.' -f '.$file.' up -d --remove-orphans;'
            ." elif command -v docker-compose >/dev/null 2>&1; then\n"
            .'helix_dc() { docker-compose'.$projectFlag.' -f '.$file.' "$@"; }'."\n"
            .'helix_project='.escapeshellarg($project)."\n"
            .'helix_max_attempts='.self::V1_MAX_RECOVERY_ATTEMPTS."\n"
            .self::v1UpScript()
            ."else echo \"Neither docker compose nor docker-compose is available on this server\" >&2; exit 127;\n"
            .'fi';
    }

    /**
     * POSIX sh. Expects helix_dc, helix_project and helix_max_attempts to be set.
     * Its exit status is the result of the last `up -d`.
     */
    private static function v1UpScript(): string
    {
        return <<<'SH'
helix_v1_up() {
  helix_log=$(mktemp)
  helix_attempt=0
  while :; do
    if helix_dc up -d >"$helix_log" 2>&1; then helix_ec=0; else helix_ec=$?; fi
    cat "$helix_log"
    if [ "$helix_ec" -eq 0 ]; then rm -f "$helix_log"; return 0; fi
    if ! grep -q 'ContainerConfig' "$helix_log"; then rm -f "$helix_log"; return "$helix_ec"; fi
    if [ "$helix_attempt" -ge "$helix_max_attempts" ]; then
      rm -f "$helix_log"
      echo "docker-compose v1 still fails with KeyError: 'ContainerConfig' after $helix_max_attempts recovery attempts. Install Compose v2 (docker compose) on this server, or remove the containers named above by hand." >&2
      return 1
    fi
    helix_attempt=$((helix_attempt + 1))

    # Containers compose was recreating: "Recreating <name> ... error".
    helix_names=$(tr -d '\r' <"$helix_log" | sed -n 's/.*Recreating \([A-Za-z0-9][A-Za-z0-9_.-]*\) \.\.\..*/\1/p' | sort -u)
    # Renamed leftovers of earlier failed recreates: "<12 hex>_<name>".
    helix_leftovers=""
    if [ -n "$helix_project" ]; then
      helix_leftovers=$(docker ps -a --filter "label=com.docker.compose.project=$helix_project" --format '{{.Names}}' 2>/dev/null | grep -E '^[0-9a-f]{12}_' || true)
    fi

    helix_services=""
    for helix_name in $helix_names; do
      helix_labels=$(docker inspect --format '{{ index .Config.Labels "com.docker.compose.project" }} {{ index .Config.Labels "com.docker.compose.service" }}' "$helix_name" 2>/dev/null || true)
      helix_cproject=${helix_labels% *}
      helix_service=${helix_labels#* }
      if [ -n "$helix_project" ] && [ "$helix_cproject" != "$helix_project" ]; then continue; fi
      if ! printf '%s\n' "$helix_service" | grep -Eq '^[A-Za-z0-9][A-Za-z0-9_.-]*$'; then continue; fi
      case " $helix_services " in *" $helix_service "*) ;; *) helix_services="$helix_services $helix_service" ;; esac
    done

    if [ -z "$helix_services" ] && [ -z "$helix_leftovers" ]; then
      rm -f "$helix_log"
      echo "docker-compose v1 failed with KeyError: 'ContainerConfig', but no container it was recreating could be found in its output." >&2
      return "$helix_ec"
    fi

    echo "docker-compose v1 hit KeyError: 'ContainerConfig' (recovery attempt $helix_attempt of $helix_max_attempts)."
    if [ -n "$helix_services" ]; then
      echo "Stopping and removing the services compose was recreating:$helix_services"
      helix_dc stop $helix_services || true
      helix_dc rm -f $helix_services || true
    fi
    # A leftover of a service that is not being recreated was already stopped by the
    # failed recreate. Remove only that container, never its service.
    for helix_name in $helix_leftovers; do
      docker inspect "$helix_name" >/dev/null 2>&1 || continue
      echo "Removing leftover container $helix_name"
      docker rm "$helix_name" >/dev/null 2>&1 || echo "Could not remove $helix_name (it may be running); leaving it." >&2
    done
  done
}
helix_v1_up

SH;
    }

    private static function prepareEnv(string $composeFile, ?string $preferredEnvFile): string
    {
        $composeEnv = escapeshellarg(dirname($composeFile).'/.env');

        $prepareEnv = 'if [ ! -f '.$composeEnv.' ]; then ';
        if (is_string($preferredEnvFile) && $preferredEnvFile !== '') {
            $preferred = escapeshellarg($preferredEnvFile);
            $prepareEnv .= 'if [ -f '.$preferred.' ]; then cp '.$preferred.' '.$composeEnv.'; '
                .'else touch '.$composeEnv.'; fi; ';
        } else {
            $prepareEnv .= 'touch '.$composeEnv.'; ';
        }
        $prepareEnv .= 'fi; ';

        return $prepareEnv;
    }

    private static function runCompose(
        string $composeFile,
        string $subcommand,
        ?string $projectName,
    ): string {
        $file = escapeshellarg($composeFile);
        $composeDir = escapeshellarg(dirname($composeFile));

        $projectFlag = self::projectFlag($projectName);

        return 'cd '.$composeDir.' && '
            .'if docker compose version >/dev/null 2>&1; then'
            .' docker compose'.$projectFlag.' -f '.$file.' '.$subcommand.';'
            .' elif command -v docker-compose >/dev/null 2>&1; then'
            .' docker-compose'.$projectFlag.' -f '.$file.' '.$subcommand.';'
            .' else echo "Neither docker compose nor docker-compose is available on this server" >&2; exit 127;'
            .' fi';
    }

    private static function projectFlag(?string $projectName): string
    {
        if (! is_string($projectName) || trim($projectName) === '') {
            return '';
        }

        return ' -p '.escapeshellarg(trim($projectName));
    }
}
