<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Interest;

class UpdateInterestConfigRequest extends BaseInterestConfigRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge([
            'savings_start'      => ['sometimes', 'date'],
            'savings_end'        => ['sometimes', 'date', 'after:savings_start'],
            'contribution_close' => ['sometimes', 'date', 'after_or_equal:savings_end'],
        ], $this->sharedConfigRules(isCreate: false));
    }
}
