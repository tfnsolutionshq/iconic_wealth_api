<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\NotificationEvent;
use App\Mail\SystemNotificationMail;
use App\Models\InAppNotification;
use App\Models\NotificationSetting;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Central dispatcher for creating persistent in-app and email notifications.
 *
 * Respects admin notification_settings toggles when mapped to a configurable
 * NotificationEvent and supports deduplication keys for scheduled reminders.
 */
final class InAppNotifier
{
    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $emailDetails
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
        bool $sendInApp = true,
        bool $sendEmail = true,
        array $emailDetails = [],
    ): ?InAppNotification {
        if ($dedupeKey !== null && InAppNotification::query()
            ->where('user_id', $recipient->getKey())
            ->where('dedupe_key', $dedupeKey)
            ->exists()) {
            return null;
        }

        $inAppAllowed = $sendInApp && ($settingEvent === null || $this->isInAppEnabled($settingEvent));
        $emailAllowed = $sendEmail && ($settingEvent === null || $this->isEmailEnabled($settingEvent));

        $notification = null;

        if ($inAppAllowed) {
            $notification = InAppNotification::query()->create([
                'user_id'    => $recipient->getKey(),
                'event'      => $event,
                'category'   => $category,
                'title'      => $title,
                'message'    => $message,
                'data'       => $data === [] ? null : $data,
                'dedupe_key' => $dedupeKey,
            ]);
        }

        if ($emailAllowed) {
            $this->dispatchEmail($recipient, $title, $message, $emailDetails);
        }

        return $notification;
    }

    /**
     * Notify all active staff members who have approval permissions (or super-admin).
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $emailDetails
     */
    public function notifyAdmins(
        string $event,
        string $category,
        string $title,
        string $message,
        array $data = [],
        ?NotificationEvent $settingEvent = null,
        bool $sendInApp = true,
        bool $sendEmail = true,
        array $emailDetails = [],
    ): void {
        $inAppAllowed = $sendInApp && ($settingEvent === null || $this->isInAppEnabled($settingEvent));
        $emailAllowed = $sendEmail && ($settingEvent === null || $this->isEmailEnabled($settingEvent));

        if (! $inAppAllowed && ! $emailAllowed) {
            return;
        }

        $admins = User::query()
            ->staff()
            ->active()
            ->get()
            ->filter(fn (User $staff): bool => $staff->can(Permissions::MEMBERS_APPROVE));

        foreach ($admins as $admin) {
            $this->notify(
                recipient: $admin,
                event: $event,
                category: $category,
                title: $title,
                message: $message,
                data: $data,
                sendInApp: $inAppAllowed,
                sendEmail: $emailAllowed,
                emailDetails: $emailDetails,
            );
        }
    }

    /**
     * Broadcast an announcement or notification to all active members.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $emailDetails
     */
    public function broadcastToActiveMembers(
        string $event,
        string $category,
        string $title,
        string $message,
        array $data = [],
        ?NotificationEvent $settingEvent = null,
        ?string $announcementId = null,
        bool $sendInApp = true,
        bool $sendEmail = true,
        array $emailDetails = [],
    ): int {
        $inAppAllowed = $sendInApp && ($settingEvent === null || $this->isInAppEnabled($settingEvent));
        $emailAllowed = $sendEmail && ($settingEvent === null || $this->isEmailEnabled($settingEvent));

        if (! $inAppAllowed && ! $emailAllowed) {
            return 0;
        }

        $now = now();
        $encodedData = $data === [] ? null : json_encode($data, JSON_THROW_ON_ERROR);
        $count = 0;

        User::query()
            ->members()
            ->active()
            ->select(['id', 'first_name', 'email'])
            ->chunkById(200, function ($members) use (
                $event,
                $category,
                $title,
                $message,
                $encodedData,
                $announcementId,
                $inAppAllowed,
                $emailAllowed,
                $emailDetails,
                $now,
                &$count
            ): void {
                $rows = [];

                foreach ($members as $member) {
                    if ($inAppAllowed) {
                        $rows[] = [
                            'id'              => (string) Str::uuid(),
                            'user_id'         => $member->id,
                            'announcement_id' => $announcementId,
                            'event'           => $event,
                            'category'        => $category,
                            'title'           => $title,
                            'message'         => $message,
                            'data'            => $encodedData,
                            'dedupe_key'      => null,
                            'read_at'         => null,
                            'created_at'      => $now,
                            'updated_at'      => $now,
                        ];
                    }

                    if ($emailAllowed) {
                        $this->dispatchEmail($member, $title, $message, $emailDetails);
                    }

                    if (! $inAppAllowed && $emailAllowed && is_string($member->email) && $member->email !== '') {
                        $count++;
                    }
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

    public function isEmailEnabled(NotificationEvent $event): bool
    {
        $enabled = NotificationSetting::query()
            ->where('event', $event->value)
            ->value('email');

        return $enabled === null ? true : (bool) $enabled;
    }

    public static function formatNaira(string|float|int $amount): string
    {
        $normalized = bcadd((string) $amount, '0', 2);
        $hasDecimals = ! str_ends_with($normalized, '.00');

        return '₦'.number_format((float) $normalized, $hasDecimals ? 2 : 0);
    }

    /**
     * @param  array<string, string>  $details
     */
    private function dispatchEmail(User $recipient, string $title, string $message, array $details = []): void
    {
        if (! is_string($recipient->email) || trim($recipient->email) === '') {
            return;
        }

        $firstName = trim((string) $recipient->first_name);
        $name = $firstName !== '' ? $firstName : 'Member';

        $mailable = new SystemNotificationMail(
            recipientName: $name,
            subjectLine: $title.' — '.config('iconic.brand.name'),
            heading: $title,
            bodyMessage: $message,
            details: $details,
        );

        if (app()->environment('production')) {
            Mail::to($recipient->email)->queue($mailable);

            return;
        }

        Mail::to($recipient->email)->send($mailable);
    }
}
