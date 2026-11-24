<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\SavingsMonthStatus;
use App\Exceptions\SavingsCycleNotAssignedException;
use App\Models\SavingsCycle;
use App\Models\SavingsMonth;
use App\Models\User;
use App\Support\SavingsCycle as SavingsCycleHelper;
use DateTimeInterface;

/**
 * Works out which savings month a member is currently saving into and which
 * month a new target should open.
 *
 * Cycle resolution:
 *   - If the member has a savings_cycle_id, use that cycle's year.
 *   - Otherwise fall back to the current calendar year.
 */
final class SavingsPeriodResolver
{
    public function __construct(
        private readonly SavingsSettings $settings,
    ) {
    }

    /**
     * The member's current savings month: the earliest month still accepting
     * contributions, or null when the member has none open.
     */
    public function activeMonth(User $member): ?SavingsMonth
    {
        return $member->savingsMonths()
            ->active()
            ->orderBy('year')
            ->orderBy('month')
            ->first();
    }

    /**
     * The period a newly created savings month should cover.
     *
     * @return array{0: int, 1: int} [year, month]
     */
    public function startPeriod(User $member, ?DateTimeInterface $now = null): array
    {
        $now ??= now();
        $cycleYear = $this->resolveCycleYear($member, (int) $now->format('Y'));

        if ($cycleYear === null) {
            throw new SavingsCycleNotAssignedException();
        }

        $firstOfCycle = [$cycleYear, SavingsCycleHelper::FIRST_MONTH];

        $latest = $member->savingsMonths()
            ->orderByDesc('year')
            ->orderByDesc('month')
            ->first();

        if ($latest === null) {
            return $firstOfCycle;
        }

        $afterLatest = SavingsCycleHelper::nextPeriod((int) $latest->year, (int) $latest->month);

        return SavingsCycleHelper::laterPeriod($firstOfCycle, $afterLatest);
    }

    /**
     * Determines whether a member joined mid-cycle in the given year (approved after Month 1).
     */
    public function isMidYearJoiner(User $member, int $year): bool
    {
        if ($member->approved_at === null) {
            return false;
        }

        $approvedYear = (int) $member->approved_at->format('Y');
        $approvedMonth = (int) $member->approved_at->format('n');

        return $approvedYear === $year && $approvedMonth > SavingsCycleHelper::FIRST_MONTH;
    }

    /**
     * Whether a specific month is a mandatory catch-up month (strictly prior
     * to the member's approval month in that cycle year).
     */
    public function isCatchUpMonth(User $member, int $year, int $month): bool
    {
        if (! $this->isMidYearJoiner($member, $year)) {
            return false;
        }

        $approvedMonth = (int) $member->approved_at->format('n');

        return $month < $approvedMonth;
    }

    /**
     * Whether a month is protected from 5th-of-the-month auto-defaulting.
     */
    public function isProtectedFromDefault(User $member, int $year, int $month): bool
    {
        if ($this->isCatchUpMonth($member, $year, $month)) {
            return true;
        }

        if (! $this->isMidYearJoiner($member, $year)) {
            return false;
        }

        $approvedMonth = (int) $member->approved_at->format('n');

        if ($month === $approvedMonth) {
            return $member->savingsMonths()
                ->where('year', $year)
                ->where('month', '<', $approvedMonth)
                ->where('status', '!=', SavingsMonthStatus::LOCKED->value)
                ->exists();
        }

        return false;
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
}
