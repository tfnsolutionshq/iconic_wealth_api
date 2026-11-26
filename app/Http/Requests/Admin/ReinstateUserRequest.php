<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\User;
use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class ReinstateUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        $target = $this->route('member');

        $permission = $target instanceof User && $target->isStaff()
            ? Permissions::STAFF_REINSTATE
            : Permissions::MEMBERS_REINSTATE;

        return $this->user()?->can($permission) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
