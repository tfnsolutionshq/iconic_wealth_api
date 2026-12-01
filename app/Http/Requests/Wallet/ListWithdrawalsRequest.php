<?php

declare(strict_types=1);

namespace App\Http\Requests\Wallet;

use App\Enums\WithdrawalStatus;
use Illuminate\Validation\Rule;
use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class ListWithdrawalsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::WALLET_VIEW) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => ['nullable', 'string', Rule::enum(WithdrawalStatus::class)],
            'search' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
