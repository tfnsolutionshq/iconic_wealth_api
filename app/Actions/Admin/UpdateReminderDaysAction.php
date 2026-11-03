<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\Models\PlatformSetting;
use App\Models\User;
use App\Services\AuditLogger;

final class UpdateReminderDaysAction
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {
    }

    /**
     * @param  list<int>  $days
     * @return list<int>
     */
    public function execute(User $actor, array $days): array
    {
        $days = array_values(array_unique(array_map('intval', $days)));
        sort($days);

        PlatformSetting::setReminder($days, $actor->id);

        $this->auditLogger->log(
            actor: $actor,
            action: 'notification_settings.updated',
            auditable: null,
            payload: [
                'record' => 'Notification settings',
                'change' => 'reminder_days=' . implode(',', $days),
                'type'   => 'access',
            ]
        );

        return $days;
    }
}

