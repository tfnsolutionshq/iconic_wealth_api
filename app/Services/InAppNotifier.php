<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\NotificationEvent;
use App\Models\InAppNotification;
use App\Models\NotificationSetting;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Support\Str;

/**
 * Central dispatcher for creating persistent in-app notifications.
 *
 * Respects admin notification_settings toggles when mapped to a configurable
 * NotificationEvent and supports deduplication keys for scheduled reminders.
 */
final class InAppNotifier
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function notify(
        User $recipient,
        string $event,
        string $category,
        string $title,
        string $message,
        array $data = [],
        ?NotificationEvent $settingEvent = null,
        ?string $dedupeKey = null,
    ): ?InAppNotification {
        if ($settingEvent !== null && ! $this->isInAppEnabled($settingEvent)) {
            return null;
        }

        if ($dedupeKey !== null && InAppNotification::query()
            ->where('user_id', $recipient->getKey())
            ->where('dedupe_key', $dedupeKey)
            ->exists()) {
            return null;
        }

        return InAppNotification::query()->create([
            'user_id' => $recipient->getKey(),
            'event' => $event,
            'category' => $category,
            'title' => $title,
            'message' => $message,
            'data' => $data === [] ? null : $data,
            'dedupe_key' => $dedupeKey,
        ]);
    }

    /**
     * Notify all active staff members who have approval permissions (or super-admin).
     *
     * @param  array<string, mixed>  $data
     */
    public function notifyAdmins(
        string $event,
        string $category,
        string $title,
        string $message,
        array $data = [],
        ?NotificationEvent $settingEvent = null,
    ): void {
        if ($settingEvent !== null && ! $this->isInAppEnabled($settingEvent)) {
            return;
        }

        $admins = User::query()
            ->staff()
            ->active()
            ->get()
            ->filter(fn (User $staff): bool => $staff->can(Permissions::MEMBERS_APPROVE));

        foreach ($admins as $admin) {
            $this->notify($admin, $event, $category, $title, $message, $data);
        }
    }

    /**
     * Broadcast an announcement or notification to all active members.
     *
     * @param  array<string, mixed>  $data
     */
    public function broadcastToActiveMembers(
        string $event,
        string $category,
        string $title,
        string $message,
        array $data = [],
        ?NotificationEvent $settingEvent = null,
        ?string $announcementId = null,
    ): int {
        if ($settingEvent !== null && ! $this->isInAppEnabled($settingEvent)) {
            return 0;
        }

        $now = now();
        $encodedData = $data === [] ? null : json_encode($data, JSON_THROW_ON_ERROR);
        $count = 0;

        User::query()
            ->members()
            ->active()
            ->select('id')
            ->chunkById(200, function ($members) use (
                $event,
                $category,
                $title,
                $message,
                $encodedData,
                $announcementId,
                $now,
                &$count
            ): void {
                $rows = [];

                foreach ($members as $member) {
                    $rows[] = [
                        'id' => (string) Str::uuid(),
                        'user_id' => $member->id,
                        'announcement_id' => $announcementId,
                        'event' => $event,
                        'category' => $category,
                        'title' => $title,
                        'message' => $message,
                        'data' => $encodedData,
                        'dedupe_key' => null,
                        'read_at' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                if ($rows !== []) {
                    InAppNotification::query()->insert($rows);
                    $count += count($rows);
                }
            });

        return $count;
    }

    public function isInAppEnabled(NotificationEvent $event): bool
    {
        $enabled = NotificationSetting::query()
            ->where('event', $event->value)
            ->value('in_app');

        return $enabled === null ? true : (bool) $enabled;
    }

    public static function formatNaira(string|float|int $amount): string
    {
        $normalized = bcadd((string) $amount, '0', 2);
        $hasDecimals = ! str_ends_with($normalized, '.00');

        return '₦'.number_format((float) $normalized, $hasDecimals ? 2 : 0);
    }
}
