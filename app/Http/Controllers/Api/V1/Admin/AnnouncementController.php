<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\NotificationEvent;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\DeleteAnnouncementRequest;
use App\Http\Requests\Admin\ListAnnouncementsRequest;
use App\Http\Requests\Admin\SendAnnouncementRequest;
use App\Http\Resources\AnnouncementResource;
use App\Models\Announcement;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\InAppNotifier;
use App\Traits\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class AnnouncementController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly InAppNotifier $notifier,
        private readonly AuditLogger $auditLogger,
    ) {
    }

    public function index(ListAnnouncementsRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $announcements = Announcement::query()
            ->with('createdBy:id,first_name,last_name')
            ->when(
                isset($validated['type']),
                fn (Builder $q): Builder => $q->where('type', $validated['type'])
            )
            ->when(
                isset($validated['from']),
                fn (Builder $q): Builder => $q->whereDate('created_at', '>=', $validated['from'])
            )
            ->when(
                isset($validated['to']),
                fn (Builder $q): Builder => $q->whereDate('created_at', '<=', $validated['to'])
            )
            ->when(
                isset($validated['search']),
                function (Builder $q) use ($validated): Builder {
                    $like = '%'.trim((string) $validated['search']).'%';

                    return $q->where(function (Builder $q) use ($like): void {
                        $q->where('title', 'like', $like)
                            ->orWhere('message', 'like', $like);
                    });
                }
            )
            ->latest()
            ->paginate((int) ($validated['per_page'] ?? 15));

        return $this->successResponse(
            data: AnnouncementResource::collection($announcements->items())->resolve(),
            message: 'Announcements retrieved successfully.',
            meta: [
                'current_page' => $announcements->currentPage(),
                'per_page' => $announcements->perPage(),
                'last_page' => $announcements->lastPage(),
                'total' => $announcements->total(),
            ],
        );
    }

    public function show(ListAnnouncementsRequest $request, Announcement $announcement): JsonResponse
    {
        $announcement->load('createdBy:id,first_name,last_name');

        return $this->successResponse(
            data: (new AnnouncementResource($announcement))->resolve(),
            message: 'Announcement retrieved successfully.',
        );
    }

    public function store(SendAnnouncementRequest $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $validated = $request->validated();

        $type = (string) ($validated['type'] ?? 'community_announcement');
        $title = isset($validated['title']) && trim((string) $validated['title']) !== ''
            ? trim((string) $validated['title'])
            : ($type === NotificationEvent::YEAR_END_ANNOUNCEMENT->value
                ? 'Year-end announcement'
                : 'Community announcement');

        $message = trim((string) $validated['message']);

        $settingEvent = $type === NotificationEvent::YEAR_END_ANNOUNCEMENT->value
            ? NotificationEvent::YEAR_END_ANNOUNCEMENT
            : null;

        $announcement = DB::transaction(function () use ($actor, $type, $title, $message, $settingEvent): Announcement {
            $announcement = Announcement::query()->create([
                'created_by_id' => $actor->id,
                'type' => $type,
                'title' => $title,
                'message' => $message,
                'recipients_count' => 0,
            ]);

            $recipientsCount = $this->notifier->broadcastToActiveMembers(
                event: $type,
                category: 'announcement',
                title: $title,
                message: $message,
                data: [
                    'announcement_id' => $announcement->id,
                    'sent_by_id' => $actor->id,
                ],
                settingEvent: $settingEvent,
                announcementId: $announcement->id,
            );

            $announcement->forceFill(['recipients_count' => $recipientsCount])->save();

            $this->auditLogger->log($actor, 'announcement.broadcast', $announcement, [
                'type' => $type,
                'title' => $title,
                'recipients_count' => $recipientsCount,
            ]);

            return $announcement->load('createdBy:id,first_name,last_name');
        });

        return $this->successResponse(
            data: (new AnnouncementResource($announcement))->resolve(),
            message: 'Announcement sent successfully.',
            code: Response::HTTP_CREATED,
        );
    }

    public function destroy(DeleteAnnouncementRequest $request, Announcement $announcement): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        DB::transaction(function () use ($actor, $announcement): void {
            $this->auditLogger->log($actor, 'announcement.deleted', $announcement, [
                'announcement_id' => $announcement->id,
                'type' => $announcement->type,
                'title' => $announcement->title,
            ]);

            $announcement->delete();
        });

        return $this->successResponse(
            message: 'Announcement deleted successfully.',
        );
    }
}
