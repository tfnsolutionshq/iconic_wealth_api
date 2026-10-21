<?php

declare(strict_types=1);

namespace App\DataTransferObjects\Savings;

use App\Enums\SavingsRule;

readonly class ChangeSavingsSettingData
{
    public function __construct(
        public SavingsRule $rule,
        public string $proposedValue,
        public string $reason,
    ) {
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            rule: SavingsRule::from((string) $data['rule']),
            proposedValue: trim((string) $data['proposed_value']),
            reason: trim((string) $data['reason']),
        );
    }
}
