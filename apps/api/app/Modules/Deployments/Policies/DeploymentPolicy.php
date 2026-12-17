<?php

declare(strict_types=1);

namespace App\Modules\Deployments\Policies;

use App\Models\User;
use App\Modules\Deployments\Models\Deployment;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Sites\Models\Site;
use App\Modules\Sites\Policies\SitePolicy;
use App\Modules\Teams\Enums\TeamRole;

class DeploymentPolicy
{
    public function viewAny(User $user, Organization $organization): bool
    {
        return $this->roleInOrganization($user, (string) $organization->getKey()) !== null;
    }

    public function view(User $user, Deployment $deployment): bool
    {
        return $this->roleInOrganization($user, $deployment->organization_id) !== null
            && $this->canSeeDeploymentSite($user, $deployment);
    }

    public function viewLogs(User $user, Deployment $deployment): bool
    {
        return $this->view($user, $deployment);
    }

    public function execute(User $user, Site $site): bool
    {
        $role = $this->roleInOrganization($user, $site->organization_id);

        if ($role === null || ! $this->canSeeSite($user, $site)) {
            return false;
        }

        if (in_array($role, [TeamRole::OWNER, TeamRole::ADMIN], true)) {
            return true;
        }

        if ($role !== TeamRole::DEVELOPER) {
            return false;
        }

        return ! $site->isProduction();
    }

    public function rollback(User $user, Deployment $deployment): bool
    {
        $role = $this->roleInOrganization($user, $deployment->organization_id);

        if ($role === null || ! $this->canSeeDeploymentSite($user, $deployment)) {
            return false;
        }

        if (in_array($role, [TeamRole::OWNER, TeamRole::ADMIN], true)) {
            return true;
        }

        if ($role !== TeamRole::DEVELOPER) {
            return false;
        }

        $deployment->loadMissing('site');
        $site = $deployment->site;

        return $site instanceof Site && ! $site->isProduction();
    }

    public function cancel(User $user, Deployment $deployment): bool
    {
        return in_array($this->roleInOrganization($user, $deployment->organization_id), [
            TeamRole::OWNER,
            TeamRole::ADMIN,
        ], true) && $this->canSeeDeploymentSite($user, $deployment);
    }

    /**
     * Team project scope lives in SitePolicy::view: a deployment is visible only
     * to members who can see its site.
     */
    private function canSeeSite(User $user, Site $site): bool
    {
        return app(SitePolicy::class)->view($user, $site);
    }

    private function canSeeDeploymentSite(User $user, Deployment $deployment): bool
    {
        $deployment->loadMissing('site');
        $site = $deployment->site;

        return $site instanceof Site && $this->canSeeSite($user, $site);
    }

    private function roleInOrganization(User $user, string $organizationId): ?TeamRole
    {
        $org = $user->organizations()->whereKey($organizationId)->first();

        if ($org === null) {
            return null;
        }

        return $user->roleInOrganization($org);
    }
}
