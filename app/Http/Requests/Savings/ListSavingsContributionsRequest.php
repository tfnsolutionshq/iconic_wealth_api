<?php

declare(strict_types=1);

namespace App\Http\Requests\Savings;

use App\Enums\SavingsContributionStatus;
use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListSavingsContributionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::SAVINGS_VIEW_OWN) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => ['nullable', 'string', Rule::enum(SavingsContributionStatus::class)],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
