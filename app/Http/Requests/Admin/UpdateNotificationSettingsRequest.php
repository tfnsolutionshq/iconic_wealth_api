<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\NotificationEvent;
use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateNotificationSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::NOTIFICATION_SETTINGS_UPDATE) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Either 'settings' array or single 'event' must be provided
            'settings'          => ['required_without:event', 'array', 'min:1'],
            'settings.*.event'  => ['required_with:settings', 'string', Rule::enum(NotificationEvent::class)],
            'settings.*.in_app' => ['nullable', 'boolean'],
            'settings.*.email'  => ['nullable', 'boolean'],
            'settings.*.sms'    => ['nullable', 'boolean'],
            'settings.*.whatsapp' => ['nullable', 'boolean'],

            'event'    => ['required_without:settings', 'string', Rule::enum(NotificationEvent::class)],
            'in_app'   => ['nullable', 'boolean'],
            'email'    => ['nullable', 'boolean'],
            'sms'      => ['nullable', 'boolean'],
            'whatsapp' => ['nullable', 'boolean'],
        ];
    }
}
