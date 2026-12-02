<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Notifications\Contracts\NotificationDispatcherInterface;
use App\Modules\Notifications\DTOs\NotificationMessage;
use App\Modules\Notifications\Models\NotificationChannel;
use App\Modules\Notifications\Requests\StoreNotificationChannelRequest;
use App\Modules\Notifications\Resources\NotificationChannelResource;
use App\Modules\Notifications\Services\NotificationChannelService;
use App\Modules\Notifications\Services\NotificationChannelTableFilterService;
use App\Modules\Organizations\Models\Organization;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class NotificationChannelController extends Controller
{
    public function __construct(
        private readonly NotificationChannelService $channels,
    ) {
    }

    public function index(
        Organization $org,
        Request $request,
        NotificationChannelTableFilterService $tableFilterService,
    ): AnonymousResourceCollection {
        $this->authorize('viewAny', [NotificationChannel::class, $org]);

        return NotificationChannelResource::collection($tableFilterService->paginate(
            query: NotificationChannel::query()
                ->withoutGlobalScope('owned_by_organization')
                ->where('organization_id', (string) $org->getKey()),
            request: $request,
        ));
    }

    public function store(Organization $org, StoreNotificationChannelRequest $request): JsonResponse
    {
        $this->authorize('create', [NotificationChannel::class, $org]);

        $actor = $request->user();
        abort_unless($actor !== null, 401);

        return NotificationChannelResource::make($this->channels->create($org, $actor, $request->toDto()))
            ->response()
            ->setStatusCode(201);
    }

    public function update(string $channel, StoreNotificationChannelRequest $request): NotificationChannelResource
    {
        $model = $this->resolveChannel($channel);
        $this->authorize('update', $model);

        return NotificationChannelResource::make($this->channels->update($model, $request->toDto()));
    }

    public function destroy(string $channel): JsonResponse
    {
        $model = $this->resolveChannel($channel);
        $this->authorize('delete', $model);

        $this->channels->delete($model);

        return response()->json(status: 204);
    }

    public function test(string $channel, NotificationDispatcherInterface $dispatcher): JsonResponse
    {
        $model = $this->resolveChannel($channel);
        $this->authorize('update', $model);

        $dispatcher->send($model, new NotificationMessage(
            title: 'Test notification from HelixDeploy',
            summary: sprintf('The "%s" channel works. Deployment notifications will arrive here.', $model->name),
            url: rtrim((string) config('helixdeploy.spa_url'), '/').'/settings/notifications',
            urlLabel: 'Open notification settings',
        ));

        // The default install writes mail to the log; saying "sent" would send people
        // looking for an email that was never going to arrive.
        $isLogMailer = config('mail.default') === 'log';

        return response()->json([
            'data' => [
                'delivered' => ! $isLogMailer,
                'message' => $isLogMailer
                    ? 'No email was sent: MAIL_MAILER is set to "log", so it was written to the API log. Configure a mail server to deliver notifications.'
                    : 'Test email queued. It should arrive within a minute.',
            ],
        ], 202);
    }

    private function resolveChannel(string $channelId): NotificationChannel
    {
        $channel = NotificationChannel::query()
            ->withoutGlobalScope('owned_by_organization')
            ->whereKey($channelId)
            ->first();

        if ($channel === null) {
            throw (new ModelNotFoundException())->setModel(NotificationChannel::class, [$channelId]);
        }

        return $channel;
    }
}
