<?php

declare(strict_types=1);

namespace App\Modules\Deployments\Services;

use App\Models\User;
use App\Modules\Deployments\Models\Deployment;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Sites\Models\Site;
use App\Modules\Teams\Contracts\TeamProjectVisibilityServiceInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Http\Request;

final class DeploymentQueryService
{
    public function __construct(
        private readonly DeploymentTableFilterService $tableFilterService,
        private readonly TeamProjectVisibilityServiceInterface $visibilityService,
    ) {
    }

    public function cursorPaginateForSite(Site $site, Request $request): CursorPaginator
    {
        return $this->tableFilterService->cursorPaginate(
            Deployment::query()
                ->withoutGlobalScope('owned_by_organization')
                ->where('site_id', (string) $site->getKey())
                ->with(['triggeredBy', 'releases', 'site.environment', 'site.server.environment']),
            $request,
        );
    }

    /**
     * A member scoped to team projects sees only deployments of sites in those
     * projects, never of a site without a project (as with SitePolicy::view).
     */
    public function cursorPaginateForOrganization(Organization $org, User $user, Request $request): CursorPaginator
    {
        $query = Deployment::query()
            ->withoutGlobalScope('owned_by_organization')
            ->where('organization_id', (string) $org->getKey())
            ->with(['triggeredBy', 'releases', 'site.environment', 'site.server.environment']);

        $visibleProjectIds = $this->visibilityService->visibleProjectIds($user, $org);

        if ($visibleProjectIds !== null) {
            $query->whereHas('site', function (Builder $site) use ($visibleProjectIds): void {
                $site->withoutGlobalScope('owned_by_organization')
                    ->whereIn('project_id', $visibleProjectIds);
            });
        }

        return $this->tableFilterService->cursorPaginate($query, $request);
    }
}
