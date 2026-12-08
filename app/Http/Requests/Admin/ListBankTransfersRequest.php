<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\BankTransferStatus;
use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListBankTransfersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::BANK_TRANSFERS_VIEW_ANY) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Admins see transfers from the moment the member confirms they paid
            'status' => ['nullable', 'string', Rule::in(['all', ...array_column(BankTransferStatus::reviewStages(), 'value')])],
            'search' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
