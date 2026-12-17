<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Services;

use App\Models\User;
use App\Modules\Notifications\DTOs\NotificationMessage;
use App\Modules\Notifications\Enums\NotificationEvent;
use App\Modules\Notifications\Events\UserNotificationCreated;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Organizations\Models\Organization;
use App\Modules\Teams\Contracts\TeamProjectVisibilityServiceInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Puts a notification in the bell of everyone who can see what it is about.
 *
 * Separate from the email channels: those are set up per organization and send to
 * any address; this always goes to members, and follows team project access.
 */
final class InAppNotificationService
{
    /**
     * Only events someone needs to act on. A bell entry for every successful deploy
     * would bury the failures.
     */
    private const EVENTS = [
        NotificationEvent::DEPLOYMENT_FAILED,
        NotificationEvent::DEPLOYMENT_ROLLED_BACK,
        NotificationEvent::DATABASE_BACKUP_FAILED,
    ];

    public function __construct(
        private readonly TeamProjectVisibilityServiceInterface $visibility,
    ) {
    }

    /**
     * @param string $path Where the notification leads, as an app path (/deployments/…).
     * @param string|null $projectId The project it concerns. Without one, only members
     *        who see every project (owners, admins, and members of no team) get it, the
     *        same people who can see servers and sites outside any project.
     * @return int How many people were notified.
     */
    public function notify(
        string $organizationId,
        NotificationEvent $event,
        NotificationMessage $message,
        ?string $path,
        ?string $projectId,
    ): int {
        if (! in_array($event, self::EVENTS, true)) {
            return 0;
        }

        $organization = Organization::query()->find($organizationId);

        if ($organization === null) {
            return 0;
        }

        $notified = 0;

        foreach ($organization->users()->get() as $user) {
            if (! $user instanceof User || ! $this->canSee($user, $organization, $projectId)) {
                continue;
            }

            $notification = UserNotification::query()->create([
                'organization_id' => $organizationId,
                'user_id' => (string) $user->getKey(),
                'event' => $event,
                'title' => $message->title,
                'summary' => $message->summary !== '' ? $message->summary : null,
                'path' => $path,
                'path_label' => $message->urlLabel,
            ]);
            $notified++;

            $this->broadcast($notification);
        }

        return $notified;
    }

    private function canSee(User $user, Organization $organization, ?string $projectId): bool
    {
        $visibleProjectIds = $this->visibility->visibleProjectIds($user, $organization);

        if ($visibleProjectIds === null) {
            return true;
        }

        return $projectId !== null && in_array($projectId, $visibleProjectIds, true);
    }

    /** The row is saved either way; an open tab that misses the push catches up on reload. */
    private function broadcast(UserNotification $notification): void
    {
        try {
            event(new UserNotificationCreated($notification));
        } catch (Throwable $exception) {
            Log::warning('Could not push a notification to open tabs.', [
                'notificationId' => $notification->getKey(),
                'message' => $exception->getMessage(),
            ]);
        }
    }
}
