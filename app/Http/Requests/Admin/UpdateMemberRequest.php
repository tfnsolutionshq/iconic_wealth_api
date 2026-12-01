<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Rules\NigerianPhoneNumber;
use App\Services\PhoneNumberNormalizer;
use App\Support\Permissions;
use App\Support\Roles;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateMemberRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if (! ($user?->can(Permissions::MEMBERS_UPDATE) ?? false)) {
            return false;
        }

        // How a member signs in and where their money goes may only be changed by a super administrator
        return $user->hasRole(Roles::SUPER_ADMIN) || ! $this->changesProtectedDetails();
    }

    /**
     * Resending a value that has not changed is allowed, so that a form which
     * submits every field keeps working. Input is already normalised here.
     */
    private function changesProtectedDetails(): bool
    {
        if ($this->hasAny(['bank_code', 'account_number'])) {
            return true;
        }

        $member = $this->route('member');

        return ($this->has('email') && $this->input('email') !== strtolower((string) $member->email))
            || ($this->has('phone') && $this->input('phone') !== $member->phone);
    }

    /**
     * Every field except the reason is optional: only what is sent is changed.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $member = $this->route('member');

        return [
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'dob' => ['sometimes', 'required', 'date_format:Y-m-d', 'before:today'],
            'phone' => ['sometimes', 'required', 'string', 'max:20', new NigerianPhoneNumber(), Rule::unique('users', 'phone')->ignore($member)],
            'email' => ['sometimes', 'required', 'string', 'lowercase', 'email', 'max:255', Rule::unique('users', 'email')->ignore($member)],
            'state_of_residence' => ['sometimes', 'required', 'string', Rule::in(config('iconic.states'))],
            'residential_address' => ['sometimes', 'required', 'string', 'max:500'],
            'next_of_kin_name' => ['sometimes', 'required', 'string', 'max:150'],
            'next_of_kin_phone' => ['sometimes', 'required', 'string', 'max:20', new NigerianPhoneNumber()],
            'bank_code' => ['sometimes', 'required', 'string', 'max:20'],
            'account_number' => ['sometimes', 'required', 'string', 'digits:10'],
            'monthly_target' => ['sometimes', 'nullable', 'numeric', 'gt:0', 'max:1000000000'],
            'first_name' => ['prohibited'],
            'last_name' => ['prohibited'],
            'gender' => ['prohibited'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $normalizer = app(PhoneNumberNormalizer::class);
        $merge = [];

        if (is_string($this->email)) {
            $merge['email'] = strtolower(trim($this->email));
        }

        foreach (['phone', 'next_of_kin_phone'] as $field) {
            if (is_string($this->input($field)) && $this->input($field) !== '') {
                $merge[$field] = $normalizer->normalize($this->input($field));
            }
        }

        $this->merge($merge);
    }
}
