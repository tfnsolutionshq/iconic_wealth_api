<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class ViewPaystackBalanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::WALLET_MANAGE_WITHDRAWALS) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }
}
