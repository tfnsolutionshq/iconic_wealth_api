<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\SavingsRule;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * Pure calendar helpers for the cooperative savings cycle.
 *
 * The cycle runs January–November; December is the payout month and never
 * accepts savings. A month stays open for contributions until the 5th of the
 * following month, after which it is closed automatically.
 */
final class SavingsCycle
{
    public const FIRST_MONTH = 1;

    public const LAST_MONTH = 11;

    // TEMPORARY: moved from 5 to 12 for team testing in December 2026. Revert to 5 afterwards.
    public const LOCK_DAY = 12;

    public static function isSavingMonth(int $month): bool
    {
        return $month >= self::FIRST_MONTH && $month <= self::LAST_MONTH;
    }

    public static function monthName(int $month): string
    {
        return SavingsRule::MONTHS[$month - 1] ?? (string) $month;
    }

    /**
     * The next saving month after the given period.
     *
     * @return array{0: int, 1: int} [year, month]
     */
    public static function nextPeriod(int $year, int $month): array
    {
        return $month < self::LAST_MONTH
            ? [$year, $month + 1]
            : [$year + 1, self::FIRST_MONTH];
    }

    /**
     * The current period, or next January when December (the payout month).
     *
     * @return array{0: int, 1: int} [year, month]
     */
    public static function currentOrNextPeriod(DateTimeInterface $now): array
    {
        $month = (int) $now->format('n');

        return self::isSavingMonth($month)
            ? [(int) $now->format('Y'), $month]
            : [(int) $now->format('Y') + 1, self::FIRST_MONTH];
    }

    /**
     * The previous saving month before the given period.
     *
     * @return array{0: int, 1: int} [year, month]
     */
    public static function previousPeriod(int $year, int $month): array
    {
        return $month > self::FIRST_MONTH
            ? [$year, $month - 1]
            : [$year - 1, self::LAST_MONTH];
    }

    /**
     * The most recent saving month whose deadline has already passed.
     *
     * A month stays open until 00:00 on the 5th of the following month, so on
     * the 4th of July the last closed month is still May.
     *
     * @return array{0: int, 1: int} [year, month]
     */
    public static function lastLockablePeriod(DateTimeInterface $now): array
    {
        $year = (int) $now->format('Y');
        $month = (int) $now->format('n');

        $boundary = (int) $now->format('j') >= self::LOCK_DAY
            ? [$year, $month]
            : self::previousPeriod($year, $month);

        return self::previousPeriod($boundary[0], $boundary[1]);
    }

    /**
     * The moment a month is closed automatically: 00:00 on the 5th of the
     * following month.
     */
    public static function deadline(int $year, int $month): CarbonImmutable
    {
        return CarbonImmutable::create($year, $month, 1)
            ->addMonthNoOverflow()
            ->setDay(self::LOCK_DAY)
            ->startOfDay();
    }

    /**
     * Return whichever period comes later.
     *
     * @param  array{0: int, 1: int}  $a
     * @param  array{0: int, 1: int}  $b
     * @return array{0: int, 1: int}
     */
    public static function laterPeriod(array $a, array $b): array
    {
        return self::comparePeriods($a, $b) >= 0 ? $a : $b;
    }

    /**
     * @param  array{0: int, 1: int}  $a
     * @param  array{0: int, 1: int}  $b
     */
    public static function comparePeriods(array $a, array $b): int
    {
        return [$a[0], $a[1]] <=> [$b[0], $b[1]];
    }

    public static function periodKey(int $year, int $month): string
    {
        return Carbon::create($year, $month, 1)->format('Y-m');
    }
}
