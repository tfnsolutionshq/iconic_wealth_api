<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Notifications;

use App\Http\Controllers\Controller;
use App\Http\Requests\Notifications\ListNotificationsRequest;
use App\Http\Requests\Notifications\ManageNotificationRequest;
use App\Http\Resources\InAppNotificationResource;
use App\Models\InAppNotification;
use App\Models\User;
use App\Traits\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class NotificationController extends Controller
{
    use ApiResponse;

    public function index(ListNotificationsRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validated();
        $status = $validated['status'] ?? 'all';

        $notifications = $user->inAppNotifications()
            ->when($status === 'unread', fn (Builder $q): Builder => $q->unread())
            ->when($status === 'read', fn (Builder $q): Builder => $q->read())
            ->when(
                isset($validated['event']),
                fn (Builder $q): Builder => $q->where('event', $validated['event'])
            )
            ->when(
                isset($validated['category']),
                fn (Builder $q): Builder => $q->where('category', $validated['category'])
            )
            ->when(
                isset($validated['search']),
                function (Builder $q) use ($validated): Builder {
                    $like = '%'.trim((string) $validated['search']).'%';

                    return $q->where(function (Builder $q) use ($like): void {
                        $q->where('title', 'like', $like)
                            ->orWhere('message', 'like', $like)
                            ->orWhere('event', 'like', $like);
                    });
                }
            )
            ->latest()
            ->paginate((int) ($validated['per_page'] ?? 15));

        $unreadCount = $user->inAppNotifications()->unread()->count();

        return $this->successResponse(
            data: InAppNotificationResource::collection($notifications->items())->resolve(),
            message: 'Notifications retrieved successfully.',
            meta: [
                'current_page' => $notifications->currentPage(),
                'per_page' => $notifications->perPage(),
                'last_page' => $notifications->lastPage(),
                'total' => $notifications->total(),
                'unread_count' => $unreadCount,
            ],
        );
    }

    public function markAsRead(ManageNotificationRequest $request, InAppNotification $notification): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($notification->user_id !== $user->getKey()) {
            return $this->errorResponse('Notification not found.', Response::HTTP_NOT_FOUND);
        }

        $notification->markAsRead();

        return $this->successResponse(
            data: (new InAppNotificationResource($notification->fresh()))->resolve(),
            message: 'Notification marked as read.',
        );
    }

    public function markAllAsRead(ManageNotificationRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $updated = $user->inAppNotifications()
            ->unread()
            ->update(['read_at' => now()]);

        return $this->successResponse(
            data: ['marked_count' => $updated],
            message: 'All notifications marked as read.',
        );
    }
}
