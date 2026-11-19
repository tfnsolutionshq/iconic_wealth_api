<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Interest;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class RejectInterestConfigRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::INTEREST_APPROVE) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'note' => ['required', 'string', 'max:1000'],
        ];
    }
}
