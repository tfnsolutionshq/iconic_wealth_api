<?php

declare(strict_types=1);

namespace App\Http\Requests\Savings;

use App\Enums\SavingsRule;
use App\Support\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ChangeSavingsSettingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::SAVINGS_SETTINGS_REQUEST_CHANGE) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'rule' => ['required', 'string', Rule::enum(SavingsRule::class)],
            'proposed_value' => ['required', 'string', ...$this->ruleValidationRules()],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.required' => 'A reason for the change is required.',
            'reason.min' => 'Please provide a more detailed reason (at least :min characters).',
        ];
    }

    protected function prepareForValidation(): void
    {
        $rule = $this->resolveRule();

        if ($rule === null || ! is_string($this->proposed_value)) {
            return;
        }

        $this->merge([
            'proposed_value' => $rule->normalize($this->proposed_value),
        ]);
    }

    private function resolveRule(): ?SavingsRule
    {
        return is_string($this->rule) ? SavingsRule::tryFrom($this->rule) : null;
    }

    /**
     * @return list<mixed>
     */
    private function ruleValidationRules(): array
    {
        return $this->resolveRule()?->validationRules() ?? [];
    }
}
