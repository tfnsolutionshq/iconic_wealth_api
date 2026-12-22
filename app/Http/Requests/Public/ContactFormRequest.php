<?php

declare(strict_types=1);

namespace App\Http\Requests\Public;

use App\Rules\NigerianPhoneNumber;
use Illuminate\Foundation\Http\FormRequest;

class ContactFormRequest extends FormRequest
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
            'full_name'    => ['required', 'string', 'max:100'],
            'phone_number' => ['required', 'string', new NigerianPhoneNumber],
            'email'        => ['required', 'email', 'max:150'],
            'topic'        => ['required', 'string', 'max:100'],
            'message'      => ['required', 'string', 'max:2000'],
        ];
    }
}
