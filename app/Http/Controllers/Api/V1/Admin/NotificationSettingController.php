<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\Admin\ListNotificationSettingsAction;
use App\Actions\Admin\UpdateNotificationSettingsAction;
use App\Actions\Admin\UpdateReminderDaysAction;
use App\Enums\NotificationEvent;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListNotificationSettingsRequest;
use App\Http\Requests\Admin\UpdateNotificationSettingsRequest;
use App\Http\Requests\Admin\UpdateReminderDaysRequest;
use App\Http\Requests\Admin\UpdateSingleNotificationSettingRequest;
use App\Http\Resources\NotificationSettingResource;
use App\Models\User;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class NotificationSettingController extends Controller
{
    use ApiResponse;

    public function index(
        ListNotificationSettingsRequest $request,
        ListNotificationSettingsAction $action
    ): JsonResponse {
        $result = $action->execute();

        return $this->successResponse(
            data: [
                'reminder_days'           => $result['reminder_days'],
                'available_reminder_days' => $result['available_reminder_days'],
                'settings'                => NotificationSettingResource::collection($result['settings'])->resolve(),
            ],
            message: 'Notification settings retrieved successfully.'
        );
    }

    public function update(
        UpdateNotificationSettingsRequest $request,
        UpdateNotificationSettingsAction $action
    ): JsonResponse {
        /** @var User $actor */
        $actor = $request->user();

        $validated = $request->validated();

        $updates = isset($validated['settings']) && is_array($validated['settings'])
            ? $validated['settings']
            : [$validated];

        $settings = $action->execute($actor, $updates);

        return $this->successResponse(
            data: NotificationSettingResource::collection($settings)->resolve(),
            message: 'Notification settings updated successfully.'
        );
    }

    public function updateSingle(
        UpdateSingleNotificationSettingRequest $request,
        string $event,
        UpdateNotificationSettingsAction $action
    ): JsonResponse {
        $validEvent = NotificationEvent::tryFrom($event);
        abort_if($validEvent === null, Response::HTTP_NOT_FOUND, "Unknown notification event: {$event}");

        /** @var User $actor */
        $actor = $request->user();

        $update   = array_merge(['event' => $validEvent->value], $request->validated());
        $settings = $action->execute($actor, [$update]);

        return $this->successResponse(
            data: NotificationSettingResource::collection($settings)->resolve(),
            message: "Notification settings for '{$validEvent->label()}' updated successfully."
        );
    }

    public function updateReminderDays(
        UpdateReminderDaysRequest $request,
        UpdateReminderDaysAction $action
    ): JsonResponse {
        /** @var User $actor */
        $actor = $request->user();

        $days = $action->execute($actor, $request->validated('reminder_days'));

        return $this->successResponse(
            data: [
                'reminder_days'           => $days,
                'available_reminder_days' => [1, 3, 5],
            ],
            message: 'Reminder days updated successfully.'
        );
    }
}
