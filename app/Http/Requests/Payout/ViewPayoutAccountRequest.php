<?php

declare(strict_types=1);

namespace App\Http\Requests\Payout;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class ViewPayoutAccountRequest extends FormRequest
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
        return [];
    }
}
