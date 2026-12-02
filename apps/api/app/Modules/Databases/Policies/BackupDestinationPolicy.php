<?php

declare(strict_types=1);

namespace App\Modules\Databases\Policies;

use App\Models\User;
use App\Modules\Databases\Models\BackupDestination;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Teams\Enums\TeamRole;

class BackupDestinationPolicy
{
    public function viewAny(User $user, Organization $org): bool
    {
        return $user->roleInOrganization($org) !== null;
    }

    public function create(User $user, Organization $org): bool
    {
        return in_array($user->roleInOrganization($org), [TeamRole::OWNER, TeamRole::ADMIN], true);
    }

    public function manage(User $user, BackupDestination $destination): bool
    {
        return $this->create($user, $destination->organization);
    }
}
