<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\SavingsContributionStatus;
use App\Enums\SavingsMonthStatus;
use App\Exceptions\SavingsCycleNotAssignedException;
use App\Models\InterestPayout;
use App\Models\SavingsContribution;
use App\Models\SavingsCycle;
use App\Models\SavingsMonth;
use App\Models\User;
use App\Support\SavingsCycle as SavingsCycleHelper;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Works out which savings month a member's money is due in.
 *
 * A member is "in sync" from the first time confirmed money reaches the current
 * calendar month. Until then they are catching up: payments fill January
 * onwards, and no month is forfeited until catch-up closes with November's
 * deadline (5 December). Once in sync, a skipped month is forfeited.
 *
 * Cycle resolution: the year of the member's assigned savings cycle. A member
 * without one cannot save.
 *
 * A year is closed for good once its payout batch exists, whatever the date:
 * the next period is then January of the following year.
 */
final class SavingsPeriodResolver
{
    public function __construct(
        private readonly SavingsSettings $settings,
    ) {
    }

    /**
     * The existing month the next payment goes into, or null when it has not
     * been created yet.
     */
    public function activeMonth(User $member, ?DateTimeInterface $now = null): ?SavingsMonth
    {
        if ($this->resolveCycleYear($member, 0) === null) {
            return $member->savingsMonths()->active()->orderBy('year')->orderBy('month')->first();
        }

        [$year, $month] = $this->startPeriod($member, $now);

        return $member->savingsMonths()
            ->active()
            ->where('year', $year)
            ->where('month', $month)
            ->first();
    }

    /**
     * The period the member's next payment or target applies to.
     *
     * @return array{0: int, 1: int} [year, month]
     */
    public function startPeriod(User $member, ?DateTimeInterface $now = null): array
    {
        [$year, $month] = $this->duePeriod($member, $now);

        while ($this->isPaidOut($year)) {
            [$year, $month] = [$year + 1, SavingsCycleHelper::FIRST_MONTH];
        }

        return [$year, $month];
    }

    /**
     * Whether the year's payout batch has been created. The batch fixes what each
     * member is paid, so money saved after it would never be paid out.
     */
    public function isPaidOut(int $year): bool
    {
        return InterestPayout::query()
            ->whereHas('config', fn ($query) => $query->where('year', $year))
            ->exists();
    }

    /**
     * The period due by the calendar and the member's progress alone.
     *
     * @return array{0: int, 1: int} [year, month]
     */
    private function duePeriod(User $member, ?DateTimeInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now());
        $cycleYear = $this->resolveCycleYear($member, $now->year);

        if ($cycleYear === null) {
            throw new SavingsCycleNotAssignedException();
        }

        if ($cycleYear > $now->year) {
            return [$cycleYear, SavingsCycleHelper::FIRST_MONTH];
        }

        if (! $this->isSynced($member)) {
            return $this->catchUpPeriod($member, $now);
        }

        $firstOpen = $this->firstOpenPeriod($now);

        $active = $member->savingsMonths()
            ->active()
            ->where('period', '>=', SavingsCycleHelper::periodKey(...$firstOpen))
            ->orderBy('period')
            ->first();

        if ($active !== null) {
            return [(int) $active->year, (int) $active->month];
        }

        $latest = $member->savingsMonths()
            ->orderByDesc('year')
            ->orderByDesc('month')
            ->first();

        $afterLatest = $latest === null
            ? [$cycleYear, SavingsCycleHelper::FIRST_MONTH]
            : SavingsCycleHelper::nextPeriod((int) $latest->year, (int) $latest->month);

        return SavingsCycleHelper::laterPeriod($firstOpen, $afterLatest);
    }

    /**
     * When confirmed money first reached the calendar month it was paid in, or
     * null when the member has never been in sync.
     */
    public function syncedAt(User $member, ?string $exceptContributionId = null): ?DateTimeInterface
    {
        return $member->savingsContributions()
            ->where('status', SavingsContributionStatus::CONFIRMED->value)
            ->whereNotNull('confirmed_at')
            ->when($exceptContributionId !== null, fn ($query) => $query->whereKeyNot($exceptContributionId))
            ->with('savingsMonth')
            ->orderBy('confirmed_at')
            ->get()
            ->first(function (SavingsContribution $contribution): bool {
                $paidAt = $contribution->confirmed_at;
                $currentPeriod = SavingsCycleHelper::periodKey(
                    $paidAt->year,
                    min($paidAt->month, SavingsCycleHelper::LAST_MONTH)
                );

                return $contribution->savingsMonth !== null
                    && $contribution->savingsMonth->period >= $currentPeriod;
            })
            ?->confirmed_at;
    }

    public function isSynced(User $member, ?string $exceptContributionId = null): bool
    {
        return $this->syncedAt($member, $exceptContributionId) !== null;
    }

    /**
     * Whether catch-up for a year is still possible: it closes with November.
     */
    public function isCatchUpOpen(int $year, ?DateTimeInterface $now = null): bool
    {
        $now = CarbonImmutable::instance($now ?? now());

        return $year === $now->year
            && $now->lt(SavingsCycleHelper::deadline($year, SavingsCycleHelper::LAST_MONTH));
    }

    /**
     * Whether a month is a past month the member still catches up on.
     */
    public function isCatchUpMonth(User $member, int $year, int $month, ?DateTimeInterface $now = null): bool
    {
        $now = CarbonImmutable::instance($now ?? now());
        $cycleYear = $this->resolveCycleYear($member, $year);

        return ($cycleYear === null || $cycleYear <= $year)
            && $this->isCatchUpOpen($year, $now)
            && $month < min($now->month, SavingsCycleHelper::LAST_MONTH)
            && ! $this->isSynced($member);
    }

    /**
     * Whether a month is protected from 5th-of-the-month auto-defaulting.
     */
    public function isProtectedFromDefault(User $member, int $year, int $month, ?DateTimeInterface $now = null): bool
    {
        $now = CarbonImmutable::instance($now ?? now());

        return $now->lt(SavingsCycleHelper::deadline($year, SavingsCycleHelper::LAST_MONTH))
            && ! $this->isSynced($member);
    }

    /**
     * The earliest saving month whose deadline has not passed.
     *
     * @return array{0: int, 1: int} [year, month]
     */
    public function firstOpenPeriod(?DateTimeInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now());
        $period = [$now->year - 1, SavingsCycleHelper::LAST_MONTH];

        while (SavingsCycleHelper::deadline(...$period)->lte($now)) {
            $period = SavingsCycleHelper::nextPeriod(...$period);
        }

        return $period;
    }

    /**
     * Resolve the cycle year for a member.
     *
     * Returns the year of the member's assigned cycle, or null if no cycle
     * has been assigned yet. Callers must treat null as "savings blocked".
     */
    public function resolveCycleYear(User $member, int $currentYear): ?int
    {
        if ($member->savings_cycle_id !== null) {
            $cycle = $member->savingsCycle ?? SavingsCycle::find($member->savings_cycle_id);

            if ($cycle !== null) {
                return (int) $cycle->year;
            }
        }

        return null;
    }

    /**
     * The earliest unfilled past month, else the current month.
     *
     * @return array{0: int, 1: int} [year, month]
     */
    private function catchUpPeriod(User $member, CarbonImmutable $now): array
    {
        $year = $now->year;

        if (! $this->isCatchUpOpen($year, $now)) {
            return [$year + 1, SavingsCycleHelper::FIRST_MONTH];
        }

        $current = min($now->month, SavingsCycleHelper::LAST_MONTH);
        $minimum = $this->settings->minimumPerPayment($year);
        $rows = $member->savingsMonths()->where('year', $year)->get()->keyBy('month');

        for ($month = SavingsCycleHelper::FIRST_MONTH; $month < $current; $month++) {
            $row = $rows->get($month);

            if ($row === null || ($row->status !== SavingsMonthStatus::LOCKED && ! $row->minimumMet($minimum))) {
                return [$year, $month];
            }
        }

        return [$year, $current];
    }
}
