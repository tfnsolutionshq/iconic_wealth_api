<?php

declare(strict_types=1);

namespace App\Http\Requests\Profile;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class ChangePasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::PROFILE_CHANGE_PASSWORD) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // The guard must be explicit: the default guard is "web", which is
            // always a guest for token authenticated API requests.
            'current_password' => ['required', 'string', 'current_password:sanctum'],
            'password' => [
                'required',
                'string',
                'confirmed',
                Password::min(8)->mixedCase()->numbers(),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'current_password.current_password' => 'The current password is incorrect.',
            'current_password.required' => 'Your current password is required.',
        ];
    }
}
