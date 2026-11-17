<?php

declare(strict_types=1);

namespace App\Http\Requests\Notifications;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class ListNotificationsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::NOTIFICATIONS_VIEW_OWN) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => ['nullable', 'string', 'in:all,unread,read'],
            'event' => ['nullable', 'string', 'max:64'],
            'category' => ['nullable', 'string', 'max:32'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
