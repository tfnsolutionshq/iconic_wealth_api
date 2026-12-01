<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Support\Roles;
use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class SendReleaseCodeRequest extends FormRequest
{
    public function authorize(): bool
    {
        // The role is required as well, so granting the permission elsewhere is not enough
        return ($this->user()?->can(Permissions::WALLET_RELEASE_WITHDRAWALS) ?? false)
            && $this->user()->hasRole(Roles::SUPER_ADMIN);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'password' => ['required', 'string', 'max:255'],
        ];
    }
}
