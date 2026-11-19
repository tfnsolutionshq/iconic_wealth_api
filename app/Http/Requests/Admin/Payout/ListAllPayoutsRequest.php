<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Payout;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class ListAllPayoutsRequest extends FormRequest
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
        return [
            'status'             => ['nullable', 'string', 'in:all,pending,paid,failed'],
            'year'               => ['nullable', 'integer', 'min:2020'],
            'interest_config_id' => ['nullable', 'uuid'],
            'from'               => ['nullable', 'date'],
            'to'                 => ['nullable', 'date', 'after_or_equal:from'],
            'search'             => ['nullable', 'string', 'max:100'],
            'per_page'           => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
