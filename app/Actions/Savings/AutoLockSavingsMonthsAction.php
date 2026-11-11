<?php

declare(strict_types=1);

namespace App\Actions\Savings;

use App\Enums\SavingsContributionStatus;
use App\Enums\SavingsLockType;
use App\Enums\SavingsMonthStatus;
use App\Models\SavingsMonth;
use App\Services\AuditLogger;
use App\Services\SavingsPeriodResolver;
use App\Support\SavingsCycle;
use DateTimeInterface;

/**
 * Closes every savings month whose deadline has passed.
 *
 * A month whose target was reached is locked; a month whose target was missed
 * is closed as defaulted. Mid-year joiners are protected on catch-up months.
 */
final class AutoLockSavingsMonthsAction
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly SavingsPeriodResolver $periods,
    ) {
    }

    /**
     * @return array{locked: int, defaulted: int}
     */
    public function execute(?DateTimeInterface $now = null): array
    {
        $now ??= now();

        [$year, $month] = SavingsCycle::lastLockablePeriod($now);
        $cutoffKey = SavingsCycle::periodKey($year, $month);

        $months = SavingsMonth::query()
            ->active()
            ->where('period', '<=', $cutoffKey)
            ->with('member')
            ->withSum(
                ['contributions as confirmed_total' => fn ($query) => $query->where(
                    'status',
                    SavingsContributionStatus::CONFIRMED->value
                )],
                'net_amount'
            )
            ->get();

        $locked = 0;
        $defaulted = 0;

        foreach ($months as $savingsMonth) {
            if ($savingsMonth->targetMet()) {
                $status = SavingsMonthStatus::LOCKED;
            } elseif ($savingsMonth->member !== null && $this->periods->isCatchUpMonth(
                $savingsMonth->member,
                (int) $savingsMonth->year,
                (int) $savingsMonth->month
            )) {
                // Catch-up months are protected from 5th-of-the-month auto-defaulting
                continue;
            } else {
                $status = SavingsMonthStatus::DEFAULTED;
            }

            $savingsMonth->forceFill([
                'status' => $status,
                'lock_type' => SavingsLockType::AUTO,
                'locked_at' => $now,
            ])->save();

            $status === SavingsMonthStatus::LOCKED ? $locked++ : $defaulted++;

            $this->auditLogger->log(null, 'savings.month.auto-closed', $savingsMonth, [
                'period' => $savingsMonth->period,
                'status' => $status->value,
                'target_amount' => $savingsMonth->target_amount === null
                    ? null
                    : (string) $savingsMonth->target_amount,
                'saved_amount' => $savingsMonth->savedAmount(),
            ]);
        }

        return ['locked' => $locked, 'defaulted' => $defaulted];
    }
}
