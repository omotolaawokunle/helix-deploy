<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Policies;

use App\Models\User;
use App\Modules\Notifications\Models\NotificationChannel;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Teams\Enums\TeamRole;

class NotificationChannelPolicy
{
    public function viewAny(User $user, Organization $org): bool
    {
        return $user->roleInOrganization($org) !== null;
    }

    public function create(User $user, Organization $org): bool
    {
        return $this->canManage($user, $org);
    }

    public function update(User $user, NotificationChannel $channel): bool
    {
        return $this->canManage($user, $channel->organization);
    }

    public function delete(User $user, NotificationChannel $channel): bool
    {
        return $this->canManage($user, $channel->organization);
    }

    private function canManage(User $user, Organization $org): bool
    {
        return in_array($user->roleInOrganization($org), [TeamRole::OWNER, TeamRole::ADMIN], true);
    }
}
