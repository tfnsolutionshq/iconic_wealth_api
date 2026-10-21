<?php

declare(strict_types=1);

namespace App\Http\Requests\Payout;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class RequestPayoutAccountChangeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::PAYOUT_ACCOUNT_REQUEST_CHANGE) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'account_number' => ['required', 'string', 'digits:10'],
            'bank_code' => ['nullable', 'string', 'max:20'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ];
    }
}
