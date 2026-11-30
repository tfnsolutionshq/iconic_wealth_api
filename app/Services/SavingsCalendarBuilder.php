<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\SavingsContributionStatus;
use App\Enums\SavingsMonthStatus;
use App\Http\Resources\SavingsMonthResource;
use App\Models\User;
use App\Support\SavingsCycle;
use Illuminate\Database\Eloquent\Builder;

/**
 * Builds a member's January–November savings calendar for a year, filling in
 * the months that have no stored row yet.
 */
final class SavingsCalendarBuilder
{
    public function __construct(
        private readonly SavingsPeriodResolver $periods,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function build(User $member, int $year): array
    {
        // The member's first savings month determines when they started
        $firstMonth = $member->savingsMonths()
            ->orderBy('year')
            ->orderBy('month')
            ->value('month');

        // Load all real rows for the requested year
        $rows = $member->savingsMonths()
            ->withCount('contributions')
            ->withSum(
                ['contributions as confirmed_total' => fn (Builder $query): Builder => $query->where(
                    'status',
                    SavingsContributionStatus::CONFIRMED->value
                )],
                'net_amount'
            )
            ->where('year', $year)
            ->get()
            ->each->setRelation('member', $member)
            ->keyBy('month');

        $calendar = [];

        for ($m = SavingsCycle::FIRST_MONTH; $m <= SavingsCycle::LAST_MONTH; $m++) {
            if ($rows->has($m)) {
                $calendar[] = (new SavingsMonthResource($rows->get($m)))->resolve();
                continue;
            }

            // Before the member's first month — not started
            if ($firstMonth !== null && $m < $firstMonth) {
                $calendar[] = $this->emptyMonth($year, $m, SavingsMonthStatus::NOT_STARTED, false, null);
                continue;
            }

            // After member started but no row yet — upcoming or missed
            $deadline = SavingsCycle::deadline($year, $m);
            $isDefaulted = $deadline->isPast() && ! $this->periods->isProtectedFromDefault($member, $year, $m);

            $calendar[] = $this->emptyMonth(
                $year,
                $m,
                $isDefaulted ? SavingsMonthStatus::DEFAULTED : SavingsMonthStatus::UPCOMING,
                $this->periods->isCatchUpMonth($member, $year, $m),
                $isDefaulted ? 'Closed automatically after '.$deadline->format('D j M') : null,
            );
        }

        return $calendar;
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyMonth(
        int $year,
        int $month,
        SavingsMonthStatus $status,
        bool $isCatchUp,
        ?string $closeNote,
    ): array {
        return [
            'id' => null,
            'year' => $year,
            'month' => $month,
            'period' => SavingsCycle::periodKey($year, $month),
            'month_name' => SavingsCycle::monthName($month),
            'is_catch_up' => $isCatchUp,
            'status' => $status->value,
            'status_label' => $status->label(),
            'target_amount' => null,
            'saved_amount' => '0.00',
            'remaining_amount' => '0.00',
            'progress_percentage' => null,
            'target_met' => false,
            'contributions_count' => 0,
            'close_note' => $closeNote,
            'deadline' => SavingsCycle::deadline($year, $month)->toIso8601String(),
        ];
    }
}
