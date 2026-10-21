<?php

declare(strict_types=1);

namespace App\Http\Requests\Savings;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class ListSavingsSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::SAVINGS_SETTINGS_VIEW) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }
}
