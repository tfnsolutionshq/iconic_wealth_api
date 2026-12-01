<?php

declare(strict_types=1);

namespace App\Http\Requests\Wallet;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class RequestWithdrawalRequest extends FormRequest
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
            // Only the amount is taken from the member. The destination is their saved account
            'amount' => [
                'required',
                'regex:/^\d{1,12}(\.\d{1,2})?$/',
                'numeric',
                'min:'.config('iconic.withdrawals.min_amount'),
                'max:1000000000',
            ],
            'note' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9\-_]+$/'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $key = $this->header('Idempotency-Key');

        if ($key !== null) {
            $this->merge(['idempotency_key' => $key]);
        }
    }
}
