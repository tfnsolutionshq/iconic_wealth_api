<?php

declare(strict_types=1);

namespace App\Http\Requests\Wallet;

use App\Enums\WalletTransactionStatus;
use App\Enums\WalletTransactionType;
use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListWalletTransactionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::WALLET_VIEW) ?? false;
    }

    public function rules(): array
    {
        return [
            'filter' => ['nullable', 'string', Rule::in(['money_in', 'money_out', 'pending', 'failed'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
