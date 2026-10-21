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
     * Normally this is the current calendar month, but it moves forward when
     * the member has already locked a later month (early lock) or when they
     * joined after the mid-year cut-off.
     *
     * @return array{0: int, 1: int} [year, month]
     */
    public function startPeriod(User $member, ?DateTimeInterface $now = null): array
    {
        $now ??= now();

        $calendar = SavingsCycle::currentOrNextPeriod($now);

        $latest = $member->savingsMonths()
            ->orderByDesc('year')
            ->orderByDesc('month')
            ->first();

        if ($latest === null) {
            $cutoff = $this->cutoffPeriod($member);

            return $cutoff === null ? $calendar : SavingsCycle::laterPeriod($calendar, $cutoff);
        }

        $afterLatest = SavingsCycle::nextPeriod((int) $latest->year, (int) $latest->month);

        return SavingsCycle::laterPeriod($calendar, $afterLatest);
    }

    /**
     * The month a member approved after the mid-year cut-off begins saving.
     *
     * @return array{0: int, 1: int}|null [year, month]
     */
    private function cutoffPeriod(User $member): ?array
    {
        $approvedAt = $member->approved_at;

        if ($approvedAt === null) {
            return null;
        }

        if ((int) $approvedAt->format('n') <= $this->settings->midYearCutoffMonth()) {
            return null;
        }

        return [(int) $approvedAt->format('Y') + 1, SavingsCycle::FIRST_MONTH];
    }
}
