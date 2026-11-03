<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\Enums\NotificationEvent;
use App\Models\NotificationSetting;
use App\Models\PlatformSetting;
use Illuminate\Database\Eloquent\Collection;

final class ListNotificationSettingsAction
{
    /**
     * @return array{
     *     reminder_days: list<int>,
     *     available_reminder_days: list<int>,
     *     settings: Collection<int, NotificationSetting>
     * }
     */
    public function execute(): array
    {
        NotificationSetting::initializeDefaults();

        $all = NotificationSetting::query()
            ->with('updatedBy')
            ->get();

        // Sort in order of enum cases
        $eventOrder = array_flip(NotificationEvent::values());

        $sorted = $all->sortBy(function (NotificationSetting $setting) use ($eventOrder): int {
            $eventKey = $setting->event instanceof NotificationEvent
                ? $setting->event->value
                : (string) $setting->event;

            return $eventOrder[$eventKey] ?? 999;
        })->values();

        return [
            'reminder_days'           => PlatformSetting::getReminder(),
            'available_reminder_days' => [1, 3, 5],
            'settings'                => $sorted,
        ];
    }
}
