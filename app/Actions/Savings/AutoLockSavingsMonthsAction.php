<?php

declare(strict_types=1);

namespace App\Actions\Savings;

use App\Enums\SavingsContributionStatus;
use App\Enums\SavingsLockType;
use App\Enums\SavingsMonthStatus;
use App\Models\SavingsMonth;
use App\Services\AuditLogger;
use App\Services\InAppNotifier;
use App\Services\SavingsPeriodResolver;
use App\Services\SavingsSettings;
use App\Support\SavingsCycle;
use DateTimeInterface;

/**
 * Closes every savings month whose deadline has passed.
 *
 * A month that has saved at least the global minimum (e.g. 10,000) is locked;
 * a month below the global minimum is closed as defaulted unless it is a
 * protected catch-up month for a mid-year joiner.
 */
final class AutoLockSavingsMonthsAction
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly SavingsPeriodResolver $periods,
        private readonly SavingsSettings $settings,
        private readonly InAppNotifier $notifier,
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
            $globalMinimum = $this->settings->minimumPerPayment(
                $savingsMonth->member !== null ? $this->settings->yearForMember($savingsMonth->member) : null
            );
            if ($savingsMonth->minimumMet($globalMinimum)) {
                $status = SavingsMonthStatus::LOCKED;
            } elseif ($savingsMonth->member !== null && $this->periods->isProtectedFromDefault(
                $savingsMonth->member,
                (int) $savingsMonth->year,
                (int) $savingsMonth->month
            )) {
                // Unmet catch-up months are protected from 5th-of-the-month auto-defaulting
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

            if ($savingsMonth->member !== null) {
                $monthName = $savingsMonth->monthName();
                $saved = InAppNotifier::formatNaira($savingsMonth->savedAmount());

                if ($status === SavingsMonthStatus::LOCKED) {
                    $this->notifier->notify(
                        recipient: $savingsMonth->member,
                        event: 'savings_month_locked',
                        category: 'savings',
                        title: "{$monthName} savings locked",
                        message: "Your {$monthName} savings of {$saved} has been locked.",
                        data: [
                            'savings_month_id' => $savingsMonth->id,
                            'period' => $savingsMonth->period,
                            'saved_amount' => $savingsMonth->savedAmount(),
                        ],
                    );
                } else {
                    $min = InAppNotifier::formatNaira($globalMinimum);
                    $this->notifier->notify(
                        recipient: $savingsMonth->member,
                        event: 'savings_month_defaulted',
                        category: 'savings',
                        title: "{$monthName} savings closed",
                        message: "{$monthName} closed without meeting the {$min} minimum (saved {$saved}).",
                        data: [
                            'savings_month_id' => $savingsMonth->id,
                            'period' => $savingsMonth->period,
                            'saved_amount' => $savingsMonth->savedAmount(),
                        ],
                    );
                }
            }
        }

        return ['locked' => $locked, 'defaulted' => $defaulted];
    }
}
