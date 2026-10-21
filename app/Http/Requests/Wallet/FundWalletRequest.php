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
            'amount' => ['required', 'numeric', 'gt:0', 'max:1000000000'],
        ];
    }
}
