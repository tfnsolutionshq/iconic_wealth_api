<?php

declare(strict_types=1);

namespace App\Http\Requests\Savings;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Marking a transfer as paid or cancelling it: acting on a bank transfer the
 * member started, so it needs the same permission as making a contribution.
 */
class ManageBankTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::SAVINGS_CONTRIBUTE) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }
}
