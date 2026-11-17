<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class SendAnnouncementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::NOTIFICATIONS_ANNOUNCE) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title' => ['nullable', 'string', 'max:150'],
            'message' => ['required', 'string', 'min:5', 'max:2000'],
            'type' => ['nullable', 'string', 'in:community_announcement,year_end_announcement'],
        ];
    }
}
