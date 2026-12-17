<?php

declare(strict_types=1);

namespace App\Modules\Sites\Policies;

use App\Models\User;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Sites\Models\Site;
use App\Modules\Deployments\Policies\DeploymentPolicy;
use App\Modules\Teams\Contracts\TeamProjectVisibilityServiceInterface;
use App\Modules\Teams\Enums\TeamRole;

class SitePolicy
{
    public function viewAny(User $user, Organization $org): bool
    {
        return $this->roleInOrganization($user, $org) !== null;
    }

    public function view(User $user, Site $site): bool
    {
        return $this->roleInOrganization($user, $site->organization) !== null
            && $this->canSeeProject($user, $site);
    }

    public function create(User $user, Organization $org): bool
    {
        $role = $this->roleInOrganization($user, $org);

        return in_array($role, [TeamRole::OWNER, TeamRole::ADMIN, TeamRole::DEVELOPER], true);
    }

    public function update(User $user, Site $site): bool
    {
        return in_array($this->roleInOrganization($user, $site->organization), [TeamRole::OWNER, TeamRole::ADMIN], true)
            && $this->canSeeProject($user, $site);
    }

    public function delete(User $user, Site $site): bool
    {
        return in_array($this->roleInOrganization($user, $site->organization), [TeamRole::OWNER, TeamRole::ADMIN], true);
    }

    public function deploy(User $user, Site $site): bool
    {
        return $this->execute($user, $site);
    }

    public function execute(User $user, Site $site): bool
    {
        return app(DeploymentPolicy::class)->execute($user, $site);
    }

    public function updateNginxConfig(User $user, Site $site): bool
    {
        return $this->update($user, $site);
    }

    public function manageEnvVars(User $user, Site $site): bool
    {
        return $this->update($user, $site);
    }

    public function revealEnvVar(User $user, Site $site): bool
    {
        return $this->update($user, $site);
    }

    public function syncEnvVars(User $user, Site $site): bool
    {
        return $this->update($user, $site);
    }

    public function pullEnvVars(User $user, Site $site): bool
    {
        return $this->update($user, $site);
    }

    public function retryDns(User $user, Site $site): bool
    {
        return in_array($this->roleInOrganization($user, $site->organization), [TeamRole::OWNER, TeamRole::ADMIN, TeamRole::DEVELOPER], true)
            && $this->canSeeProject($user, $site);
    }

    public function retrySsl(User $user, Site $site): bool
    {
        return in_array($this->roleInOrganization($user, $site->organization), [TeamRole::OWNER, TeamRole::ADMIN, TeamRole::DEVELOPER], true)
            && $this->canSeeProject($user, $site);
    }

    public function renewSsl(User $user, Site $site): bool
    {
        return in_array($this->roleInOrganization($user, $site->organization), [TeamRole::OWNER, TeamRole::ADMIN], true);
    }

    public function setupLaravelWorkers(User $user, Site $site): bool
    {
        return in_array($this->roleInOrganization($user, $site->organization), [TeamRole::OWNER, TeamRole::ADMIN], true);
    }

    public function viewLogs(User $user, Site $site): bool
    {
        return $this->view($user, $site);
    }

    public function browseDatabase(User $user, Site $site): bool
    {
        return $this->view($user, $site);
    }

    /**
     * Team project scope: a scoped member sees only sites in their team's projects,
     * and, as with servers, never a site without a project.
     */
    private function canSeeProject(User $user, Site $site): bool
    {
        $organization = $site->organization;

        if (! $organization instanceof Organization) {
            return false;
        }

        $visibleProjectIds = app(TeamProjectVisibilityServiceInterface::class)
            ->visibleProjectIds($user, $organization);

        if ($visibleProjectIds === null) {
            return true;
        }

        return $site->project_id !== null
            && in_array((string) $site->project_id, $visibleProjectIds, true);
    }

    private function roleInOrganization(User $user, Organization $org): ?TeamRole
    {
        return $user->roleInOrganization($org);
    }
}
