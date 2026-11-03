<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class UpdateSingleNotificationSettingRequest extends FormRequest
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
            'in_app'   => ['nullable', 'boolean'],
            'email'    => ['nullable', 'boolean'],
            'sms'      => ['nullable', 'boolean'],
            'whatsapp' => ['nullable', 'boolean'],
        ];
    }
}
