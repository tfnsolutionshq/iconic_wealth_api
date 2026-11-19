<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Interest;

use App\Enums\InterestConfigStatus;
use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListInterestConfigsRequest extends FormRequest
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
            'status'   => ['nullable', 'string', Rule::in(array_column(InterestConfigStatus::cases(), 'value'))],
            'year'     => ['nullable', 'integer', 'min:2020'],
            'search'   => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
