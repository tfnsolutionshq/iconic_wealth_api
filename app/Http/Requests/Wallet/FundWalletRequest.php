<?php

declare(strict_types=1);

namespace App\Http\Requests\Wallet;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class FundWalletRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::WALLET_FUND) ?? false;
    }

    public function rules(): array
    {
        return [
            // Plain decimals only: no exponents, and never more than two places
            'amount' => ['required', 'regex:/^\d{1,12}(\.\d{1,2})?$/', 'numeric', 'gt:0', 'max:1000000000'],
        ];
    }
}
