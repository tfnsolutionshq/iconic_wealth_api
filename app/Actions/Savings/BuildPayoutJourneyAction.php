<?php

declare(strict_types=1);

namespace App\Actions\Savings;

use App\Enums\InterestConfigStatus;
use App\Enums\InterestPayoutStatus;
use App\Models\InterestConfig;
use App\Models\InterestPayout;
use App\Models\User;
use App\Services\SavingsPeriodResolver;
use App\Services\SavingsSettings;
use App\Support\SavingsCycle;
use Illuminate\Database\Eloquent\Builder;

/**
 * A member's progress from saving to payout for one year.
 *
 * Steps complete strictly in order, and the first incomplete one is active.
 */
final class BuildPayoutJourneyAction
{
    public function __construct(
        private readonly SavingsPeriodResolver $periods,
        private readonly SavingsSettings $settings,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function execute(User $member, int $year, ?int $cycleYear): array
    {
        $savingClosed = $this->periods->isPaidOut($year)
            || now()->gte(SavingsCycle::deadline($year, SavingsCycle::LAST_MONTH));

        $steps = [
            [
                'title' => 'Saving year',
                'description' => $this->savingDescription($savingClosed),
                'done' => $savingClosed,
            ],
            [
                'title' => 'Interest calculated',
                'description' => 'After '.SavingsCycle::monthName(SavingsCycle::LAST_MONTH).' closes on '
                    .SavingsCycle::deadline($year, SavingsCycle::LAST_MONTH)->format('D j M'),
                // Figures can still change until they are submitted for approval
                'done' => $this->configReached($year, [
                    InterestConfigStatus::SUBMITTED,
                    InterestConfigStatus::APPROVED,
                    InterestConfigStatus::DISBURSING,
                    InterestConfigStatus::COMPLETED,
                ]),
            ],
            [
                'title' => 'Approval',
                'description' => 'Interest and payout approved by Iconic Wealth Hub',
                'done' => $this->configReached($year, [
                    InterestConfigStatus::APPROVED,
                    InterestConfigStatus::DISBURSING,
                    InterestConfigStatus::COMPLETED,
                ]),
            ],
            [
                'title' => 'Payout day',
                'description' => 'You withdraw your savings and interest',
                'done' => $this->isMemberPaid($member, $year),
            ],
        ];

        $previousDone = true;
        $journey = [];

        foreach ($steps as $index => $step) {
            $completed = $previousDone && $step['done'];

            $journey[] = [
                'step' => $index + 1,
                'title' => $step['title'],
                'description' => $step['description'],
                'completed' => $completed,
                'active' => $previousDone && ! $completed,
            ];

            $previousDone = $completed;
        }

        return [
            'year' => $year,
            'payout_date' => $this->settings->payoutDate($cycleYear),
            'steps' => $journey,
        ];
    }

    private function savingDescription(bool $closed): string
    {
        $period = SavingsCycle::monthName(SavingsCycle::FIRST_MONTH)
            .'–'.SavingsCycle::monthName(SavingsCycle::LAST_MONTH);

        if ($closed) {
            return "{$period} · closed";
        }

        // December is the payout month, so November is the last month ever open
        $openMonth = SavingsCycle::monthName(min((int) now()->format('n'), SavingsCycle::LAST_MONTH));

        return "{$period} · {$openMonth} open";
    }

    /**
     * @param  list<InterestConfigStatus>  $statuses
     */
    private function configReached(int $year, array $statuses): bool
    {
        return InterestConfig::query()
            ->where('year', $year)
            ->whereIn('status', array_column($statuses, 'value'))
            ->exists();
    }

    private function isMemberPaid(User $member, int $year): bool
    {
        return InterestPayout::query()
            ->where('member_id', $member->getKey())
            ->where('status', InterestPayoutStatus::PAID->value)
            ->whereHas('config', fn (Builder $query): Builder => $query->where('year', $year))
            ->exists();
    }
}
