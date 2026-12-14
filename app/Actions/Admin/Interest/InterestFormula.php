<?php

declare(strict_types=1);

namespace App\Actions\Admin\Interest;

use App\Models\SavingsCycle as SavingsCycleModel;
use App\Support\SavingsCycle;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * Per annum interest where each payment earns for the months it is held:
 *
 *     interest = Σ(payment × months held) × rate% × days per month ÷ days per year
 *
 * The admin may set both day counts on a year's savings cycle. Unset, a month
 * counts as 30 days and the year as 365, so twelve months earn 360/365 of the
 * annual rate.
 *
 * Interest runs to the end of the cycle's last interest month (October unless the
 * admin changes it). Money for, or arriving in, a later month earns nothing, so a
 * bulk payment at the end of the year cannot raise a member's interest or tier.
 */
final class InterestFormula
{
    public const DEFAULT_DAYS_PER_MONTH = 30;

    public const DEFAULT_DAYS_PER_YEAR = 365;

    public const DEFAULT_LAST_MONTH = 10;

    /**
     * The interest settings in force for a year.
     *
     * @return array{interest_days_per_month: int, interest_days_per_year: int, interest_last_month: int}
     */
    public static function settings(int $year): array
    {
        $cycle = SavingsCycleModel::forYear($year);

        return [
            'interest_days_per_month' => $cycle?->interest_days_per_month ?? self::DEFAULT_DAYS_PER_MONTH,
            'interest_days_per_year' => $cycle?->interest_days_per_year ?? self::DEFAULT_DAYS_PER_YEAR,
            'interest_last_month' => $cycle?->interest_last_month ?? self::DEFAULT_LAST_MONTH,
        ];
    }

    /**
     * Months a payment earns for, counting the month it starts in.
     *
     * A payment made on time counts from its savings month, even when the
     * deadline falls in the next month. A later one (catch-up or late) counts
     * from the month the money actually arrived.
     */
    public static function monthsHeld(
        int $year,
        int $savingsMonth,
        ?DateTimeInterface $paidAt,
        int $lastMonth = self::DEFAULT_LAST_MONTH,
    ): int
    {
        $from = $savingsMonth;

        if ($paidAt !== null) {
            $paidAt = Carbon::instance($paidAt);

            if ($paidAt->gt(SavingsCycle::deadline($year, $savingsMonth)->endOfDay())) {
                if ($paidAt->year > $year) {
                    return 0;
                }

                $from = $paidAt->month;
            }
        }

        return max(0, $lastMonth - $from + 1);
    }

    /**
     * The unrounded interest; the caller applies the configured rounding once.
     *
     * @param  string  $amountMonths  each payment multiplied by its months held, summed
     * @param  string  $rate  annual percentage
     * @param  int  $year  the savings year, whose day counts apply
     */
    public static function interest(string $amountMonths, string $rate, int $year): string
    {
        $days = self::settings($year);
        $numerator = bcmul(bcmul($amountMonths, $rate, 6), (string) $days['interest_days_per_month'], 6);

        // Divided last so that nothing is lost to an early truncation
        return bcdiv($numerator, bcmul('100', (string) $days['interest_days_per_year']), 10);
    }
}
