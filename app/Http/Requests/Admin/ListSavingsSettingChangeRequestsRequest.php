<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\SavingsRule;
use App\Enums\SavingsSettingChangeStatus;
use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListSavingsSettingChangeRequestsRequest extends FormRequest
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
        return [
            'status' => ['nullable', 'string', Rule::enum(SavingsSettingChangeStatus::class)],
            'rule' => ['nullable', 'string', Rule::enum(SavingsRule::class)],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
