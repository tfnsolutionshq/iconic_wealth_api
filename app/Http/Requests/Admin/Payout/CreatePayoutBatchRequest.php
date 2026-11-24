<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Payout;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class CreatePayoutBatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::INTEREST_DISBURSE) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }
}
