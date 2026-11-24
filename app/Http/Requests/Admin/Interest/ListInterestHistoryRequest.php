<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Interest;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class ListInterestHistoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null) {
            return false;
        }

        return $user->can(Permissions::INTEREST_DISBURSE)
            || $user->can(Permissions::INTEREST_CONFIGURE);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'search'   => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
