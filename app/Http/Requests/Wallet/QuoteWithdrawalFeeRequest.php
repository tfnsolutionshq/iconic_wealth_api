<?php

declare(strict_types=1);

namespace App\Http\Requests\Wallet;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class QuoteWithdrawalFeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::WALLET_WITHDRAW) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'amount' => [
                'required',
                'regex:/^\d{1,12}(\.\d{1,2})?$/',
                'numeric',
                'min:'.config('iconic.withdrawals.min_amount'),
                'max:1000000000',
            ],
        ];
    }
}
