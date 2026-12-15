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
            // Null means no number of defaulted months forfeits interest
            'interest_default_limit'      => ['sometimes', 'nullable', 'integer', 'between:1,11'],
            // Interest day counts; null restores 30 and 365. Narrow ranges stop a typo changing payouts
            'interest_days_per_month'     => ['sometimes', 'nullable', 'integer', 'between:28,31'],
            'interest_days_per_year'      => ['sometimes', 'nullable', 'integer', 'between:360,366'],
            // The last saving month that earns interest; null restores October
            'interest_last_month'         => ['sometimes', 'nullable', 'integer', 'between:1,11'],
        ];
    }

    protected function prepareForValidation(): void
    {
        // An admin who types 0 means "no limit", which is stored as null
        if (in_array($this->input('interest_default_limit'), [0, '0'], true)) {
            $this->merge(['interest_default_limit' => null]);
        }

        if (is_string($this->mid_year_cutoff_month)) {
            $this->merge([
                'mid_year_cutoff_month' => ucfirst(strtolower(trim($this->mid_year_cutoff_month))),
            ]);
        }
    }
}
