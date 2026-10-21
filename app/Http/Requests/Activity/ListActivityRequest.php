<?php

declare(strict_types=1);

namespace App\Http\Requests\Activity;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListActivityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::SAVINGS_VIEW_OWN) ?? false;
    }

    public function rules(): array
    {
        return [
            'filter' => ['nullable', 'string', Rule::in(['contributions', 'payouts', 'pending', 'failed'])],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
