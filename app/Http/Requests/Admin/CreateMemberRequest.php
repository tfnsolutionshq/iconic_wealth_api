<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\Gender;
use App\Rules\NigerianPhoneNumber;
use App\Services\PhoneNumberNormalizer;
use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class CreateMemberRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::MEMBERS_CREATE) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'first_name'              => ['required', 'string', 'max:100'],
            'last_name'               => ['required', 'string', 'max:100'],
            'dob'                     => ['required', 'date_format:Y-m-d', 'before:today'],
            'gender'                  => ['required', 'string', Rule::enum(Gender::class)],
            'email'                   => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:users,email'],
            'phone'                   => ['nullable', 'string', 'max:20', new NigerianPhoneNumber()],
            'state_of_residence'      => ['required', 'string', 'max:100'],
            'residential_address'     => ['required', 'string', 'max:255'],
            'how_heard_about_us'      => ['required', 'string', 'max:255'],
            'next_of_kin_name'        => ['required', 'string', 'max:150'],
            'next_of_kin_relationship' => ['required', 'string', 'max:100'],
            'next_of_kin_phone'       => ['required', 'string', 'max:20', new NigerianPhoneNumber()],
            'password'                => ['required', 'string', 'confirmed', Password::min(8)->mixedCase()->numbers()],
            'referred_by'             => ['nullable', 'string', 'max:50'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $normalizer = app(PhoneNumberNormalizer::class);

        $merge = [];

        if (is_string($this->email)) {
            $merge['email'] = strtolower(trim($this->email));
        }

        if (is_string($this->phone) && $this->phone !== '') {
            $merge['phone'] = $normalizer->normalize($this->phone);
        }

        if (is_string($this->next_of_kin_phone)) {
            $merge['next_of_kin_phone'] = $normalizer->normalize($this->next_of_kin_phone);
        }

        if ($merge !== []) {
            $this->merge($merge);
        }
    }
}
