<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\Enums\SavingsMonthStatus;
use App\Models\InterestConfig;
use App\Models\User;
use App\Services\InterestEligibilityResolver;
use App\Services\SavingsCalendarBuilder;
use App\Services\SavingsSettings;
use App\Support\SavingsCycle;

/**
 * Assembles the savings-year section of the admin member record.
 */
final class BuildMemberDetailAction
{
    private const PAYOUT_MONTH = 12;

    public function __construct(
        private readonly SavingsCalendarBuilder $calendar,
        private readonly SavingsSettings $settings,
        private readonly InterestEligibilityResolver $eligibility,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function savingsYear(User $member, int $year): array
    {
        $totalSaved = '0.00';
        $monthsSaved = 0;
        $defaultedReason = null;
        $currentMonth = null;
        $months = [];

        foreach ($this->calendar->build($member, $year) as $row) {
            $saved = (string) $row['saved_amount'];
            $isSaved = $row['status'] === SavingsMonthStatus::LOCKED->value;
            $totalSaved = bcadd($totalSaved, $saved, 2);
            $monthsSaved += $isSaved ? 1 : 0;

            // Only stored months count against interest, as on the platform report
            if ($row['id'] !== null
                && $row['status'] === SavingsMonthStatus::DEFAULTED->value
                && bccomp($saved, '0', 2) === 0) {
                $defaultedReason = $row['month_name'].' closed with nothing saved';
            }

            $isAccepting = in_array($row['status'], [
                SavingsMonthStatus::OPEN->value,
                SavingsMonthStatus::AWAITING_TARGET->value,
            ], true);

            if ($currentMonth === null && $isAccepting) {
                $currentMonth = [
                    'month' => $row['month'],
                    'month_name' => $row['month_name'],
                    'status' => $row['status'],
                    'status_label' => $row['status_label'],
                    'saved_amount' => $saved,
                ];
            }

            $months[] = [
                'month' => $row['month'],
                'month_name' => $row['month_name'],
                'status' => $row['status'],
                'status_label' => $row['status_label'],
                'saved_amount' => $saved,
                'is_saved' => $isSaved,
                'is_payout_month' => false,
            ];
        }

        $months[] = [
            'month' => self::PAYOUT_MONTH,
            'month_name' => SavingsCycle::monthName(self::PAYOUT_MONTH),
            'status' => 'payout',
            'status_label' => 'Payout month',
            'saved_amount' => '0.00',
            'is_saved' => false,
            'is_payout_month' => true,
        ];

        $config = InterestConfig::query()
            ->where('year', $year)
            ->with(['selectedMembers:id', 'ranges'])
            ->first();

        $interest = $this->eligibility->resolve(
            $config,
            $config?->entries()->where('member_id', $member->id)->first(),
            $member->id,
            $year,
            $totalSaved,
            $defaultedReason,
        );

        return [
            'year' => $year,
            'interest' => $interest + [
                'is_provisional' => $config !== null && $config->calculation_run_at === null,
            ],
            'months' => $months,
            'total_saved' => $totalSaved,
            'monthly_target' => $this->monthlyTarget($member, $year, $currentMonth['month'] ?? null),
            'months_saved' => $monthsSaved,
            'total_months' => SavingsCycle::LAST_MONTH,
            'current_month' => $currentMonth,
        ];
    }

    /**
     * The target of the current month, else of the latest month in the year,
     * falling back to the platform minimum.
     */
    private function monthlyTarget(User $member, int $year, ?int $currentMonth): string
    {
        $month = $member->savingsMonths()
            ->where('year', $year)
            ->when($currentMonth !== null, fn ($query) => $query->where('month', $currentMonth))
            ->orderByDesc('month')
            ->first();

        $minimum = $this->settings->minimumPerPayment($year);

        return $month?->effectiveGoal($minimum) ?? $minimum;
    }
}
