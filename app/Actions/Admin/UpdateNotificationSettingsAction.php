<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\Enums\NotificationEvent;
use App\Models\NotificationSetting;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

final class UpdateNotificationSettingsAction
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {
    }

    /**
     * @param  array<int, array{
     *     event: string,
     *     in_app?: bool|null,
     *     email?: bool|null,
     *     sms?: bool|null,
     *     whatsapp?: bool|null
     * }>  $updates
     * @return Collection<int, NotificationSetting>
     */
    public function execute(User $actor, array $updates): Collection
    {
        return DB::transaction(function () use ($actor, $updates): Collection {
            $changedLabels = [];
            $channelChanges = [];

            foreach ($updates as $update) {
                $eventValue = $update['event'];

                /** @var NotificationSetting $setting */
                $setting = NotificationSetting::query()->firstOrCreate(
                    ['event' => $eventValue],
                    [
                        'in_app' => true,
                        'email' => true,
                        'sms' => false,
                        'whatsapp' => false,
                    ]
                );

                $fieldsToUpdate = ['updated_by_id' => $actor->id];

                foreach (['in_app', 'email', 'sms', 'whatsapp'] as $channel) {
                    if (array_key_exists($channel, $update) && $update[$channel] !== null) {
                        $boolVal = (bool) $update[$channel];
                        if ($setting->{$channel} !== $boolVal) {
                            $channelChanges[] = "{$setting->eventLabel()}: {$channel}=" . ($boolVal ? 'on' : 'off');
                        }
                        $fieldsToUpdate[$channel] = $boolVal;
                    }
                }

                $setting->update($fieldsToUpdate);
                $changedLabels[] = $setting->eventLabel();
            }

            $summary = ! empty($channelChanges)
                ? implode('; ', array_slice($channelChanges, 0, 3)) . (count($channelChanges) > 3 ? '...' : '')
                : 'Updated ' . implode(', ', array_unique($changedLabels));

            $this->auditLogger->log(
                actor: $actor,
                action: 'notification_settings.updated',
                auditable: null,
                payload: [
                    'record' => 'Notification settings',
                    'change' => $summary,
                    'type' => 'access',
                    'events_updated' => array_unique($changedLabels),
                ]
            );

            // Return full fresh ordered list as a Collection
            $all = NotificationSetting::query()->with('updatedBy')->get();
            $eventOrder = array_flip(NotificationEvent::values());

            return $all->sortBy(function (NotificationSetting $s) use ($eventOrder): int {
                $key = $s->event instanceof NotificationEvent ? $s->event->value : (string) $s->event;

                return $eventOrder[$key] ?? 999;
            })->values();
        });
    }
}

