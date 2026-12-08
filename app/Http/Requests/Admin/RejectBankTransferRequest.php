<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class RejectBankTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::BANK_TRANSFERS_APPROVE) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ];
    }
}
