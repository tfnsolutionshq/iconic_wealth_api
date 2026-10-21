<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Rules\NigerianPhoneNumber;
use App\Services\PhoneNumberNormalizer;
use App\Support\Permissions;
use App\Support\Roles;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class CreateStaffRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::STAFF_CREATE) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['required', 'string', 'max:20', new NigerianPhoneNumber(), 'unique:users,phone'],
            'role' => ['required', 'string', Rule::in(Roles::staff())],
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
        $phones = app(PhoneNumberNormalizer::class);
        $data = $this->all();

        if (isset($data['email']) && is_string($data['email'])) {
            $data['email'] = strtolower(trim($data['email']));
        }

        if (isset($data['phone']) && is_string($data['phone'])) {
            $data['phone'] = $phones->normalize($data['phone']);
        }

        $this->merge($data);
    }
}
