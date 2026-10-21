<?php

declare(strict_types=1);

namespace App\Http\Requests\Payout;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class ListMemberPayoutAccountChangeRequestsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::PAYOUT_ACCOUNT_VIEW_OWN) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'status' => ['nullable', 'string', 'in:pending,approved,rejected'],
            'search' => ['nullable', 'string', 'max:100'],
        ];
    }
}
