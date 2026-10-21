<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Enums\UserStatus;
use App\Rules\NigerianPhoneNumber;
use App\Services\PhoneNumberNormalizer;
use App\Support\TokenAbility;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class CompleteMemberRegistrationRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null
            && $user->status === UserStatus::PENDING_PROFILE_COMPLETION
            && ($user->currentAccessToken()?->can(TokenAbility::REGISTRATION_COMPLETE) ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'next_of_kin_name' => ['required', 'string', 'max:150'],
            'relationship' => ['required', 'string', 'max:100'],
            'next_of_kin_phone' => ['required', 'string', 'max:20', new NigerianPhoneNumber()],
            'password' => [
                'required',
                'string',
                'confirmed',
                Password::min(8)->mixedCase()->numbers(),
            ],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->next_of_kin_phone)) {
            $this->merge([
                'next_of_kin_phone' => app(PhoneNumberNormalizer::class)->normalize($this->next_of_kin_phone),
            ]);
        }
    }
}
