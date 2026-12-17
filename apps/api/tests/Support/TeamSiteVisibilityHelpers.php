<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Projects\Models\Project;
use App\Modules\Servers\Enums\ManagementMode;
use App\Modules\Servers\Enums\ServerProvider;
use App\Modules\Servers\Enums\ServerStatus;
use App\Modules\Servers\Models\Server;
use App\Modules\Sites\Enums\SiteStatus;
use App\Modules\Sites\Models\Site;
use App\Modules\Teams\Enums\TeamRole;
use App\Modules\Teams\Models\Team;
use Illuminate\Support\Str;

/**
 * One organization with:
 * - an owner;
 * - a developer on a team scoped to "Allowed Project";
 * - a developer on no team (no project scope, sees everything).
 *
 * Every site sits on one shared server in the allowed project, so the
 * per-server list has to filter sites as well as servers.
 *
 * @return array{org: Organization, owner: User, scoped: User, unscoped: User, server: Server, allowed: Site, blocked: Site, unassigned: Site}
 */
function siteVisibilityFixture(): array
{
    $org = Organization::query()->create([
        'name' => 'Site Visibility Org',
        'slug' => 'site-visibility-'.Str::random(6),
        'master_key_encrypted' => '{}',
        'settings' => [],
    ]);
    $org->generateAndStoreMasterKey();

    $makeUser = fn (TeamRole $role): User => tap(
        User::factory()->create([
            'email_verified_at' => now(),
            'current_organization_id' => (string) $org->getKey(),
        ]),
        fn (User $user) => $org->users()->attach($user->getKey(), ['role' => $role->value]),
    );

    $owner = $makeUser(TeamRole::OWNER);
    $scoped = $makeUser(TeamRole::DEVELOPER);
    $unscoped = $makeUser(TeamRole::DEVELOPER);

    $allowedProject = Project::query()->create([
        'organization_id' => (string) $org->getKey(),
        'name' => 'Allowed Project',
        'description' => null,
    ]);
    $blockedProject = Project::query()->create([
        'organization_id' => (string) $org->getKey(),
        'name' => 'Blocked Project',
        'description' => null,
    ]);

    $team = Team::query()->create([
        'organization_id' => (string) $org->getKey(),
        'name' => 'Scoped Team',
        'slug' => 'scoped-team',
    ]);
    $team->users()->attach($scoped->getKey(), ['role' => TeamRole::DEVELOPER->value]);
    $team->projects()->attach($allowedProject->getKey());

    $server = Server::query()->create([
        'organization_id' => (string) $org->getKey(),
        'project_id' => (string) $allowedProject->getKey(),
        'hostname' => 'shared.example.test',
        'ip_address' => '203.0.113.30',
        'ssh_port' => 22,
        'ssh_user' => 'deploy',
        'provider' => ServerProvider::GENERIC->value,
        'status' => ServerStatus::ACTIVE->value,
        'management_mode' => ManagementMode::MANAGED->value,
        'created_by' => (string) $owner->getKey(),
    ]);

    $makeSite = fn (string $domain, ?Project $project): Site => Site::query()->create([
        'server_id' => (string) $server->getKey(),
        'organization_id' => (string) $org->getKey(),
        'project_id' => $project?->getKey(),
        'domain' => $domain,
        'aliases' => [],
        'webroot' => "/var/www/{$domain}/current/public",
        'runtime' => 'php',
        'deploy_mode' => 'git',
        'deploy_branch' => 'main',
        'run_migrations' => true,
        'docker_compose_path' => 'docker-compose.yml',
        'status' => SiteStatus::ACTIVE->value,
    ]);

    return [
        'org' => $org,
        'owner' => $owner,
        'scoped' => $scoped,
        'unscoped' => $unscoped,
        'server' => $server,
        'allowed' => $makeSite('allowed-app.example.test', $allowedProject),
        'blocked' => $makeSite('blocked-app.example.test', $blockedProject),
        'unassigned' => $makeSite('loose-app.example.test', null),
    ];
}
