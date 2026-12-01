<?php

declare(strict_types=1);

namespace App\Actions\Admin\Interest;

use App\Support\SavingsCycle;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * Per annum interest where each payment earns for the months it is held:
 *
 *     interest = Σ(payment × months held) × rate% × 30 ÷ 365
 *
 * A month counts as 30 days and the year as 365, so twelve months earn 360/365
 * of the annual rate. Interest runs to the end of the last saving month.
 */
final class InterestFormula
{
    public const DAYS_PER_MONTH = '30';

    public const DAYS_PER_YEAR = '365';

    /**
     * Months a payment earns for, counting the month it starts in.
     *
     * A payment made on time counts from its savings month, even when the
     * deadline falls in the next month. A later one (catch-up or late) counts
     * from the month the money actually arrived.
     */
    public static function monthsHeld(int $year, int $savingsMonth, ?DateTimeInterface $paidAt): int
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

        return max(0, SavingsCycle::LAST_MONTH - $from + 1);
    }

    /**
     * The unrounded interest; the caller applies the configured rounding once.
     *
     * @param  string  $amountMonths  each payment multiplied by its months held, summed
     * @param  string  $rate  annual percentage
     */
    public static function interest(string $amountMonths, string $rate): string
    {
        $numerator = bcmul(bcmul($amountMonths, $rate, 6), self::DAYS_PER_MONTH, 6);

        // Divided last so that nothing is lost to an early truncation
        return bcdiv($numerator, bcmul('100', self::DAYS_PER_YEAR), 10);
    }
}
