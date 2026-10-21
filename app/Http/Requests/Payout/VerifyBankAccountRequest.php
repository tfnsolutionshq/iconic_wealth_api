<?php

declare(strict_types=1);

namespace App\Http\Requests\Payout;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class VerifyBankAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::PAYOUT_ACCOUNT_VERIFY) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'bank_code' => ['required', 'string', 'max:20'],
            'account_number' => ['required', 'string', 'digits:10'],
        ];
    }
}
