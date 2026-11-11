<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\SavingsMonth;
use App\Models\User;
use App\Support\SavingsCycle;
use DateTimeInterface;

/**
 * Works out which savings month a member is currently saving into and which
 * month a new target should open.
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
     * Every member begins saving from Month 1 (January) of the cycle year.
     * Subsequent months advance sequentially (Month 1 -> Month 2 -> ...).
     * Members approved after the mid-year cutoff start January of the next year.
     *
     * @return array{0: int, 1: int} [year, month]
     */
    public function startPeriod(User $member, ?DateTimeInterface $now = null): array
    {
        $now ??= now();

        $latest = $member->savingsMonths()
            ->orderByDesc('year')
            ->orderByDesc('month')
            ->first();

        if ($latest === null) {
            $cutoff = $this->cutoffPeriod($member, $now);

            return $cutoff ?? [(int) $now->format('Y'), SavingsCycle::FIRST_MONTH];
        }

        return SavingsCycle::nextPeriod((int) $latest->year, (int) $latest->month);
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

        return $approvedYear === $year && $approvedMonth > SavingsCycle::FIRST_MONTH;
    }

    /**
     * Determines whether a specific month is currently protected as a catch-up month.
     *
     * A month is a catch-up month if:
     * 1. The member joined mid-year in that cycle year ($approvedMonth > 1).
     * 2. The member has not yet caught up through their approved month
     *    (or this month is strictly prior to their approved month).
     */
    public function isCatchUpMonth(User $member, int $year, int $month): bool
    {
        if (! $this->isMidYearJoiner($member, $year)) {
            return false;
        }

        $approvedMonth = (int) $member->approved_at->format('n');

        if ($month < $approvedMonth) {
            return true;
        }

        if ($month === $approvedMonth) {
            return $member->savingsMonths()
                ->where('year', $year)
                ->where('month', '<', $approvedMonth)
                ->where('status', '!=', \App\Enums\SavingsMonthStatus::LOCKED->value)
                ->exists();
        }

        return false;
    }

    /**
     * The month a member approved after the mid-year cut-off begins saving.
     *
     * @return array{0: int, 1: int}|null [year, month]
     */
    private function cutoffPeriod(User $member, ?DateTimeInterface $now = null): ?array
    {
        $approvedAt = $member->approved_at ?? $now;

        if ($approvedAt === null) {
            return null;
        }

        if ((int) $approvedAt->format('n') <= $this->settings->midYearCutoffMonth()) {
            return null;
        }

        return [(int) $approvedAt->format('Y') + 1, SavingsCycle::FIRST_MONTH];
    }
}
