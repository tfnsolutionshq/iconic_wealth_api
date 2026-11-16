<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\SavingsRule;
use App\Models\SavingsSetting;
use App\Support\SavingsCycle;

/**
 * Read access to the admin-configured savings rules, falling back to the
 * registry defaults when a rule has never been persisted.
 */
final class SavingsSettings
{
    public function value(SavingsRule $rule): string
    {
        $value = SavingsSetting::query()->where('rule', $rule->value)->value('value');

        return is_string($value) && $value !== '' ? $value : $rule->default();
    }

    public function minimumPerPayment(): string
    {
        return $this->value(SavingsRule::MINIMUM_PER_PAYMENT);
    }

    public function platformChargePerPayment(): string
    {
        return $this->value(SavingsRule::PLATFORM_CHARGE_PER_PAYMENT);
    }

    /**
     * The mid-year joining cut-off expressed as a month number (September => 9).
     */
    public function midYearCutoffMonth(): int
    {
        $index = array_search($this->value(SavingsRule::MID_YEAR_JOINING_CUTOFF), SavingsRule::MONTHS, true);

        return $index === false ? SavingsCycle::LAST_MONTH : $index + 1;
    }
}
