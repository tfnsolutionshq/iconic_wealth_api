<?php

declare(strict_types=1);

namespace App\Actions\Savings;

use App\Enums\SavingsMonthStatus;
use App\Exceptions\InvalidSavingsTargetException;
use App\Exceptions\SavingsCycleNotStartedException;
use App\Models\SavingsMonth;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\SavingsPeriodResolver;
use App\Services\SavingsSettings;
use App\Support\SavingsCycle;
use Illuminate\Support\Facades\DB;

/**
 * Sets (or updates) the monthly savings target.
 *
 * The target belongs to the member's current savings month. When the member
 * has no month open yet, one is created for the period they are due to save
 * in — respecting the mid-year cut-off and any early lock.
 */
final class SetSavingsTargetAction
{
    public function __construct(
        private readonly SavingsPeriodResolver $periods,
        private readonly SavingsSettings $settings,
        private readonly AuditLogger $auditLogger,
    ) {
    }

    public function execute(User $member, string $targetAmount): SavingsMonth
    {
        $target = bcadd($targetAmount, '0', 2);
        $minimum = bcadd($this->settings->minimumPerPayment(), '0', 2);

        if (bccomp($target, $minimum, 2) < 0) {
            throw new InvalidSavingsTargetException($minimum);
        }

        return DB::transaction(function () use ($member, $target): SavingsMonth {
            $month = $this->periods->activeMonth($member);

            if ($month === null) {
                [$startYear] = $this->periods->startPeriod($member);

                if ($startYear > (int) now()->format('Y') + 1) {
                    throw new SavingsCycleNotStartedException($startYear);
                }

                return $this->openMonth($member, $target);
            }

            return $this->updateTarget($member, $month, $target);
        });
    }

    private function openMonth(User $member, string $target): SavingsMonth
    {
        [$year, $monthNumber] = $this->periods->startPeriod($member);

        $month = SavingsMonth::query()->create([
            'member_id' => $member->getKey(),
            'year' => $year,
            'month' => $monthNumber,
            'period' => SavingsCycle::periodKey($year, $monthNumber),
            'target_amount' => $target,
            'status' => SavingsMonthStatus::OPEN,
            'target_set_at' => now(),
        ]);

        $this->auditLogger->log($member, 'savings.target.set', $month, [
            'period' => $month->period,
            'target_amount' => $target,
        ]);

        return $month;
    }

    private function updateTarget(User $member, SavingsMonth $month, string $target): SavingsMonth
    {
        $saved = $month->savedAmount();

        if (bccomp($target, $saved, 2) < 0) {
            throw new InvalidSavingsTargetException($saved, alreadySaved: true);
        }

        $previous = $month->target_amount;

        $month->forceFill([
            'target_amount' => $target,
            'status' => SavingsMonthStatus::OPEN,
            'target_set_at' => now(),
        ])->save();

        $this->auditLogger->log($member, 'savings.target.updated', $month, [
            'period' => $month->period,
            'previous_target' => $previous,
            'target_amount' => $target,
        ]);

        return $month;
    }
}
