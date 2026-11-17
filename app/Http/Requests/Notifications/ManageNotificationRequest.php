<?php

declare(strict_types=1);

namespace App\Http\Requests\Notifications;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class ManageNotificationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::NOTIFICATIONS_MANAGE_OWN) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }
}
