<?php

declare(strict_types=1);

namespace App\Modules\Servers\Policies;

use App\Models\User;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Servers\Enums\ManagementMode;
use App\Modules\Servers\Models\Server;
use App\Modules\Teams\Contracts\TeamProjectVisibilityServiceInterface;
use App\Modules\Teams\Enums\TeamRole;

class ServerPolicy
{
    public function viewAny(User $user, Organization $org): bool
    {
        return $this->roleInOrganization($user, $org) !== null;
    }

    public function view(User $user, Server $server): bool
    {
        if ($this->roleInOrganization($user, $server->organization) === null) {
            return false;
        }

        $project = $server->project;

        if ($project === null) {
            return app(TeamProjectVisibilityServiceInterface::class)
                ->visibleProjectIds($user, $server->organization) === null;
        }

        return app(TeamProjectVisibilityServiceInterface::class)->canAccessProject($user, $project);
    }

    public function create(User $user, Organization $org): bool
    {
        return in_array($this->roleInOrganization($user, $org), [TeamRole::OWNER, TeamRole::ADMIN], true);
    }

    public function update(User $user, Server $server): bool
    {
        return in_array($this->roleInOrganization($user, $server->organization), [TeamRole::OWNER, TeamRole::ADMIN], true);
    }

    public function delete(User $user, Server $server): bool
    {
        return $this->roleInOrganization($user, $server->organization) === TeamRole::OWNER;
    }

    public function provision(User $user, Server $server): bool
    {
        if ($server->management_mode === ManagementMode::OBSERVE) {
            return false;
        }

        return in_array($this->roleInOrganization($user, $server->organization), [TeamRole::OWNER, TeamRole::ADMIN], true);
    }

    public function manageServices(User $user, Server $server): bool
    {
        if ($server->management_mode === ManagementMode::OBSERVE) {
            return false;
        }

        return in_array($this->roleInOrganization($user, $server->organization), [TeamRole::OWNER, TeamRole::ADMIN], true);
    }

    public function runCommands(User $user, Server $server): bool
    {
        $role = $this->roleInOrganization($user, $server->organization);

        if (in_array($role, [TeamRole::OWNER, TeamRole::ADMIN], true)) {
            return true;
        }

        if ($role !== TeamRole::DEVELOPER) {
            return false;
        }

        $environmentName = strtolower((string) $server->environment?->name);

        return in_array($environmentName, ['staging', 'stage', 'development', 'dev'], true);
    }

    public function viewLogs(User $user, Server $server): bool
    {
        return $this->view($user, $server);
    }

    public function viewSslCertificates(User $user, Server $server): bool
    {
        return $this->view($user, $server);
    }

    public function viewServiceCredentials(User $user, Server $server): bool
    {
        return $this->view($user, $server);
    }

    public function revealServiceCredentials(User $user, Server $server): bool
    {
        return in_array($this->roleInOrganization($user, $server->organization), [TeamRole::OWNER, TeamRole::ADMIN], true);
    }

    public function browseDatabases(User $user, Server $server, \App\Packages\DatabaseBrowser\Enums\DatabaseEngine $engine): bool
    {
        if (! $this->view($user, $server)) {
            return false;
        }

        $installed = collect($server->installed_services ?? []);

        return $installed->get($engine->value)['installed'] ?? false;
    }

    /**
     * Create, drop, back up and restore. Owners and admins, on managed servers.
     */
    public function manageDatabases(User $user, Server $server, \App\Packages\DatabaseBrowser\Enums\DatabaseEngine $engine): bool
    {
        return $this->manageServices($user, $server)
            && (collect($server->installed_services ?? [])->get($engine->value)['installed'] ?? false);
    }

    public function syncSslCertificates(User $user, Server $server): bool
    {
        if ($server->management_mode === ManagementMode::OBSERVE) {
            return false;
        }

        return in_array($this->roleInOrganization($user, $server->organization), [TeamRole::OWNER, TeamRole::ADMIN], true);
    }

    public function renewSslCertificates(User $user, Server $server): bool
    {
        return $this->syncSslCertificates($user, $server);
    }

    public function adoptSslCertificates(User $user, Server $server): bool
    {
        return $this->syncSslCertificates($user, $server);
    }

    private function roleInOrganization(User $user, Organization $org): ?TeamRole
    {
        return $user->roleInOrganization($org);
    }
}
