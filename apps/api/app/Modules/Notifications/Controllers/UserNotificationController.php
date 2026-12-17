<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Notifications\Models\UserNotification;
use App\Modules\Notifications\Resources\UserNotificationResource;
use App\Modules\Organizations\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The signed-in person's own notifications. Every query is by user and organization,
 * so nobody can list or mark another person's notifications.
 */
class UserNotificationController extends Controller
{
    private const DEFAULT_PER_PAGE = 20;

    private const MAX_PER_PAGE = 50;

    public function index(Organization $org, Request $request): AnonymousResourceCollection
    {
        $user = $this->member($request, $org);
        $organizationId = (string) $org->getKey();

        $notifications = UserNotification::query()
            ->forRecipient($user, $organizationId)
            ->when(
                $request->boolean('unread'),
                static fn ($query) => $query->whereNull('read_at'),
            )
            ->latest()
            ->paginate(
                perPage: min(max($request->integer('per_page', self::DEFAULT_PER_PAGE), 1), self::MAX_PER_PAGE),
                page: max($request->integer('page', 1), 1),
            );

        return UserNotificationResource::collection($notifications)->additional([
            'meta' => ['unreadCount' => $this->unreadCount($user, $organizationId)],
        ]);
    }

    public function markRead(string $notification, Request $request): UserNotificationResource
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $record = UserNotification::query()
            ->whereKey($notification)
            ->where('user_id', (string) $user->getKey())
            ->firstOrFail();

        if ($record->read_at === null) {
            $record->forceFill(['read_at' => now()])->save();
        }

        return new UserNotificationResource($record);
    }

    public function markAllRead(Organization $org, Request $request): JsonResponse
    {
        $user = $this->member($request, $org);

        $updated = UserNotification::query()
            ->forRecipient($user, (string) $org->getKey())
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json(['updated' => $updated]);
    }

    private function member(Request $request, Organization $org): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        abort_unless($user->roleInOrganization($org) !== null, 403);

        return $user;
    }

    private function unreadCount(User $user, string $organizationId): int
    {
        return UserNotification::query()
            ->forRecipient($user, $organizationId)
            ->whereNull('read_at')
            ->count();
    }
}
