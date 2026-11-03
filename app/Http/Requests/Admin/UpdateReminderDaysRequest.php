<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class UpdateReminderDaysRequest extends FormRequest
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
            'reminder_days'   => ['required', 'array', 'min:1'],
            'reminder_days.*' => ['integer', 'in:1,3,5'],
        ];
    }
}

