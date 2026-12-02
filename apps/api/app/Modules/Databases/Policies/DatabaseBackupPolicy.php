<?php

declare(strict_types=1);

namespace App\Modules\Databases\Policies;

use App\Models\User;
use App\Modules\Databases\Models\DatabaseBackup;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Teams\Enums\TeamRole;

class DatabaseBackupPolicy
{
    /**
     * Across the whole organization, including servers a team member may not see.
     */
    public function viewAny(User $user, Organization $org): bool
    {
        return in_array($user->roleInOrganization($org), [TeamRole::OWNER, TeamRole::ADMIN], true);
    }

    public function delete(User $user, DatabaseBackup $backup): bool
    {
        return $this->viewAny($user, $backup->organization);
    }
}
