<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Approving a transfer: there is nothing to submit, only the permission to check.
 */
class ReviewBankTransferRequest extends FormRequest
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
        return [];
    }
}
