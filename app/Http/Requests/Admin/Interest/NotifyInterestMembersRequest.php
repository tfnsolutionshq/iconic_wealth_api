<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Interest;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class NotifyInterestMembersRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null) {
            return false;
        }

        return $user->can(Permissions::INTEREST_CONFIGURE)
            || $user->can(Permissions::INTEREST_DISBURSE);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'channels'   => ['nullable', 'array'],
            'channels.*' => ['string', 'in:in_app,email,sms,whatsapp'],
        ];
    }
}
