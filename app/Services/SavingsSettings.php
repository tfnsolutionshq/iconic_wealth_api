<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\SavingsRule;
use App\Models\SavingsCycle;
use App\Models\SavingsSetting;
use App\Models\User;
use App\Support\SavingsCycle as SavingsCycleHelper;

/**
 * Read access to the savings rules for a given cycle year.
 *
 * Resolution order:
 *   1. SavingsCycle row for the requested year
 *   2. Legacy SavingsSetting global row (backwards-compat)
 *   3. SavingsRule enum default
 */
final class SavingsSettings
{
    public function forYear(int $year): ?SavingsCycle
    {
        return SavingsCycle::forYear($year);
    }

    public function yearForMember(User $member): ?int
    {
        if ($member->savings_cycle_id === null) {
            return null;
        }

        $cycle = $member->relationLoaded('savingsCycle')
            ? $member->savingsCycle
            : SavingsCycle::find($member->savings_cycle_id);

        return $cycle !== null ? (int) $cycle->year : null;
    }

    public function minimumPerPayment(?int $year = null): string
    {
        if ($year !== null) {
            $cycle = SavingsCycle::forYear($year);
            if ($cycle !== null) {
                return bcadd((string) $cycle->minimum_per_payment, '0', 2);
            }
        }

        return $this->legacyValue(SavingsRule::MINIMUM_PER_PAYMENT);
    }

    public function platformChargePerPayment(?int $year = null): string
    {
        if ($year !== null) {
            $cycle = SavingsCycle::forYear($year);
            if ($cycle !== null) {
                return bcadd((string) $cycle->platform_charge_per_payment, '0', 2);
            }
        }

        return $this->legacyValue(SavingsRule::PLATFORM_CHARGE_PER_PAYMENT);
    }

    /**
     * The mid-year joining cut-off as a month number (1–12) for the given year.
     */
    public function midYearCutoffMonth(?int $year = null): int
    {
        if ($year !== null) {
            $cycle = SavingsCycle::forYear($year);
            if ($cycle !== null) {
                return $cycle->cutoffMonthNumber();
            }
        }

        $monthName = $this->legacyValue(SavingsRule::MID_YEAR_JOINING_CUTOFF);
        $index = array_search($monthName, SavingsRule::MONTHS, true);

        return $index === false ? SavingsCycleHelper::LAST_MONTH : $index + 1;
    }

    public function payoutDate(?int $year = null): string
    {
        if ($year !== null) {
            $cycle = SavingsCycle::forYear($year);
            if ($cycle !== null) {
                return $cycle->payout_date->toDateString();
            }
        }

        return $this->legacyValue(SavingsRule::PAYOUT_DATE);
    }

    /**
     * Legacy fallback: read from the old flat savings_settings table.
     */
    private function legacyValue(SavingsRule $rule): string
    {
        $value = SavingsSetting::query()->where('rule', $rule->value)->value('value');

        return is_string($value) && $value !== '' ? $value : $rule->default();
    }
}
