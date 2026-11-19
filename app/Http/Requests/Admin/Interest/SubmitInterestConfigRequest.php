<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Interest;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class SubmitInterestConfigRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::INTEREST_CONFIGURE) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'note' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
