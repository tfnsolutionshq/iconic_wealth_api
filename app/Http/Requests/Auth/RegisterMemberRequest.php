<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Enums\Gender;
use App\Rules\NigerianPhoneNumber;
use App\Services\PhoneNumberNormalizer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RegisterMemberRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'dob' => [
                'required',
                'date_format:Y-m-d',
                'after:1900-01-01',
                'before_or_equal:'.now()->subYears(18)->toDateString(),
            ],
            'gender' => ['required', Rule::enum(Gender::class)],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['required', 'string', 'max:20', new NigerianPhoneNumber(), 'unique:users,phone'],
            'state_of_residence' => ['required', 'string', Rule::in(config('iconic.states'))],
            'residential_address' => ['required', 'string', 'max:500'],
            'how_heard_about_us' => ['required', 'string', 'max:150'],
            'referred_by' => ['nullable', 'string', 'max:20'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $phones = app(PhoneNumberNormalizer::class);
        $data = $this->all();

        if (isset($data['email']) && is_string($data['email'])) {
            $data['email'] = strtolower(trim($data['email']));
        }

        if (isset($data['phone']) && is_string($data['phone'])) {
            $data['phone'] = $phones->normalize($data['phone']);
        }

        if (isset($data['referred_by']) && is_string($data['referred_by'])) {
            $referredBy = trim($data['referred_by']);

            if ($referredBy === '') {
                $data['referred_by'] = null;
            } elseif ($phones->looksLikePhone($referredBy)) {
                $data['referred_by'] = $phones->normalize($referredBy);
            } else {
                $data['referred_by'] = strtoupper($referredBy);
            }
        }

        $this->merge($data);
    }
}
