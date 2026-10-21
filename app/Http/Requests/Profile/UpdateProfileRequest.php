<?php

declare(strict_types=1);

namespace App\Http\Requests\Profile;

use App\Rules\NigerianPhoneNumber;
use App\Services\PhoneNumberNormalizer;
use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProfileRequest extends FormRequest
{
    /**
     * Fields a member may never change through self-service.
     * Identity, contact and attribution details are locked after registration
     * and can only be corrected by staff.
     *
     * @var list<string>
     */
    private const LOCKED_FIELDS = [
        'first_name',
        'last_name',
        'email',
        'phone',
        'dob',
        'gender',
        'how_heard_about_us',
        'referred_by',
        'member_id',
        'user_type',
        'status',
        'password',
    ];

    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::PROFILE_UPDATE) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'state_of_residence' => ['sometimes', 'required', 'string', Rule::in(config('iconic.states'))],
            'residential_address' => ['sometimes', 'required', 'string', 'max:500'],
            'next_of_kin_name' => ['sometimes', 'required', 'string', 'max:150'],
            'relationship' => ['sometimes', 'required', 'string', 'max:100'],
            'next_of_kin_phone' => ['sometimes', 'required', 'string', 'max:20', new NigerianPhoneNumber()],
            ...array_fill_keys(self::LOCKED_FIELDS, ['prohibited']),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $messages = [];

        foreach (self::LOCKED_FIELDS as $field) {
            $messages[$field.'.prohibited'] = 'The :attribute cannot be changed. Please contact support.';
        }

        return $messages;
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
