<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Interest;

class StoreInterestConfigRequest extends BaseInterestConfigRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge([
            'year'               => ['required', 'integer', 'min:2020', 'unique:interest_configs,year'],
            'savings_start'      => ['required', 'date'],
            'savings_end'        => ['required', 'date', 'after:savings_start'],
            'contribution_close' => ['required', 'date', 'after_or_equal:savings_end'],
        ], $this->sharedConfigRules(isCreate: true));
    }
}
