<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Interest;

use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;

abstract class BaseInterestConfigRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::INTEREST_CONFIGURE) ?? false;
    }

    /**
     * Shared validation rules for rate configuration fields.
     *
     * @return array<string, mixed>
     */
    protected function sharedConfigRules(bool $isCreate): array
    {
        $presence = $isCreate ? 'required' : 'sometimes';

        return [
            'rate_type'            => ['sometimes', 'in:fixed,range'],
            'rate'                 => ['nullable', 'numeric', 'min:0.01', 'max:100'],
            'ranges'               => ['nullable', 'array'],
            'ranges.*.from_amount' => ['required_with:ranges', 'numeric', 'min:0'],
            'ranges.*.to_amount'   => ['nullable', 'numeric'],
            'ranges.*.rate'        => ['required_with:ranges', 'numeric', 'min:0', 'max:100'],
            'rounding'             => [$presence, 'in:naira,kobo,nearest_naira,round_down_naira'],
            'applies_to'           => [$presence, 'in:all,selected'],
            'member_ids'           => ['required_if:applies_to,selected', 'array', 'min:1'],
            'member_ids.*'         => ['uuid', 'exists:users,id'],
            'proportional_basis'   => [$presence, 'boolean'],
        ];
    }
}
