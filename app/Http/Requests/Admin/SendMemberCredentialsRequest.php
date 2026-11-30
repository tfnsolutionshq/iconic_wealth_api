<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class SendMemberCredentialsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::MEMBERS_RESET_CREDENTIALS) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'action' => ['required', 'string', 'in:resend_invite,reset_password'],
            'channel' => ['required', 'string', 'in:email,sms,email_and_sms'],
        ];
    }
}
