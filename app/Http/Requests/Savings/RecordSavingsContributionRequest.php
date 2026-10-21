<?php

declare(strict_types=1);

namespace App\Http\Requests\Savings;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class RecordSavingsContributionRequest extends FormRequest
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
        return [
            'amount' => ['required', 'numeric', 'gt:0', 'max:1000000000'],
            'channel' => ['nullable', 'string', 'max:30'],
        ];
    }
}
