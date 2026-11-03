<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\NotificationSetting;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin NotificationSetting
 */
class NotificationSettingResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $eventValue = $this->event instanceof \BackedEnum ? $this->event->value : (string) $this->event;

        return [
            'id'          => $this->id,
            'event'       => $eventValue,
            'event_label' => $this->eventLabel(),
            'in_app'      => (bool) $this->in_app,
            'email'       => (bool) $this->email,
            'sms'         => (bool) $this->sms,
            'whatsapp'    => (bool) $this->whatsapp,
            'channels'    => [
                'in_app'   => (bool) $this->in_app,
                'email'    => (bool) $this->email,
                'sms'      => (bool) $this->sms,
                'whatsapp' => (bool) $this->whatsapp,
            ],
            'updated_by' => $this->updatedBy ? [
                'id'    => $this->updatedBy->id,
                'name'  => $this->updatedBy->full_name,
                'email' => $this->updatedBy->email,
            ] : null,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
