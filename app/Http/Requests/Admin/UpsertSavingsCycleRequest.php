<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\SavingsRule;
use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpsertSavingsCycleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::SAVINGS_SETTINGS_REQUEST_CHANGE) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'year'                        => ['required', 'integer', 'min:2020', 'max:2100'],
            'minimum_per_payment'         => ['required', 'numeric', 'gt:0', 'max:1000000000'],
            'platform_charge_per_payment' => ['required', 'numeric', 'gte:0', 'max:1000000000'],
            'mid_year_cutoff_month'       => ['required', 'string', Rule::in(SavingsRule::MONTHS)],
            'payout_date'                 => ['required', 'date'],
            // Capped at 28 so the day exists in every month
            'lock_day'                    => ['sometimes', 'integer', 'between:1,28'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->mid_year_cutoff_month)) {
            $this->merge([
                'mid_year_cutoff_month' => ucfirst(strtolower(trim($this->mid_year_cutoff_month))),
            ]);
        }
    }
}
