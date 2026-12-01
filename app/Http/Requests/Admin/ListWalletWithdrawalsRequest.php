<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\WithdrawalStatus;
use Illuminate\Validation\Rule;
use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class ListWalletWithdrawalsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::WALLET_MANAGE_WITHDRAWALS) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // "open" (the default) is everything still holding the money of a member
            'status' => ['nullable', 'string', Rule::in(['all', 'open', ...array_column(WithdrawalStatus::cases(), 'value')])],
            'needs_attention' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
