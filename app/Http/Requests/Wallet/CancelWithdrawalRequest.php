<?php

declare(strict_types=1);

namespace App\Http\Requests\Wallet;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class CancelWithdrawalRequest extends FormRequest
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
        return [];
    }
}
