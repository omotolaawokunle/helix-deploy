import type { CommandPreset } from '@/features/commands/components/CommandRunnerTab.vue'
import type { Site } from '@/types'

/**
 * Common one-off commands per runtime. They run in the site's current release, and
 * for PHP sites `php`/`composer` resolve to the site's PHP version on the server.
 */
const PRESETS_BY_RUNTIME: Record<string, CommandPreset[]> = {
  php: [
    { label: 'artisan about', command: 'php artisan about' },
    { label: 'migrate:status', command: 'php artisan migrate:status' },
    { label: 'migrate', command: 'php artisan migrate --force' },
    { label: 'optimize:clear', command: 'php artisan optimize:clear' },
    { label: 'optimize', command: 'php artisan optimize' },
    { label: 'queue:restart', command: 'php artisan queue:restart' },
    { label: 'queue:failed', command: 'php artisan queue:failed' },
    { label: 'storage:link', command: 'php artisan storage:link' },
    { label: 'tail laravel.log', command: 'tail -n 200 storage/logs/laravel.log' },
  ],
  nodejs: [
    { label: 'pm2 status', command: 'pm2 status' },
    { label: 'npm ls', command: 'npm ls --depth=0' },
    { label: 'npm run build', command: 'npm run build' },
    { label: 'node -v', command: 'node -v' },
  ],
  python: [
    { label: 'migrate', command: 'python3 manage.py migrate --noinput' },
    { label: 'showmigrations', command: 'python3 manage.py showmigrations' },
    { label: 'collectstatic', command: 'python3 manage.py collectstatic --noinput' },
    { label: 'pip list', command: 'pip list' },
  ],
  docker: [
    { label: 'compose ps', command: 'docker compose ps' },
    { label: 'compose logs', command: 'docker compose logs --tail=200' },
  ],
  go: [
    { label: 'git log', command: 'git log -5 --oneline' },
  ],
  static: [
    { label: 'list files', command: 'ls -la' },
  ],
}

const COMMON: CommandPreset[] = [
  { label: 'current commit', command: 'git log -1 --oneline' },
  { label: 'disk usage', command: 'du -sh .' },
]

export function presetsForSite(site: Pick<Site, 'runtime'>): CommandPreset[] {
  return [...(PRESETS_BY_RUNTIME[site.runtime] ?? []), ...COMMON]
}
