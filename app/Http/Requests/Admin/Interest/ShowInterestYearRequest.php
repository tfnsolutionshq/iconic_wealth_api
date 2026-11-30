<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Interest;

use App\Enums\InterestEntryStatus;
use App\Enums\InterestPayoutStatus;
use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ShowInterestYearRequest extends FormRequest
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
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(InterestPayoutStatus::class)],
            'eligibility' => ['nullable', Rule::enum(InterestEntryStatus::class)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
