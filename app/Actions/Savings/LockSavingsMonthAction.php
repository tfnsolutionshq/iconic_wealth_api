<?php

declare(strict_types=1);

namespace App\Actions\Savings;

use App\Enums\SavingsLockType;
use App\Enums\SavingsMonthStatus;
use App\Exceptions\SavingsMonthNotLockableException;
use App\Exceptions\SavingsMonthNotFoundException;
use App\Exceptions\SavingsTargetNotMetException;
use App\Models\SavingsMonth;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\InAppNotifier;
use App\Services\SavingsPeriodResolver;
use App\Services\SavingsSettings;

/**
 * Closes one of the member's savings months early.
 *
 * Personal targets are goals; a month can be locked anytime as long as the
 * member has saved at least the global minimum target (e.g. 10,000).
 * Catch-up months cannot be locked manually—they auto-lock upon payment.
 */
final class LockSavingsMonthAction
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly SavingsSettings $settings,
        private readonly SavingsPeriodResolver $periods,
        private readonly InAppNotifier $notifier,
    ) {
    }

    public function execute(User $member, SavingsMonth $month): SavingsMonth
    {
        if ($month->member_id !== $member->getKey()) {
            throw new SavingsMonthNotFoundException();
        }

        if ($month->status->isTerminal()) {
            throw new SavingsMonthNotLockableException();
        }

        if ($this->periods->isCatchUpMonth($member, (int) $month->year, (int) $month->month)) {
            throw new SavingsMonthNotLockableException(
                'Catch-up months are locked automatically upon payment and cannot be locked manually.'
            );
        }

        $globalMinimum = $this->settings->minimumPerPayment($this->settings->yearForMember($member));

        if (! $month->minimumMet($globalMinimum)) {
            throw new SavingsTargetNotMetException($globalMinimum, $month->savedAmount());
        }

        $month->forceFill([
            'status' => SavingsMonthStatus::LOCKED,
            'lock_type' => SavingsLockType::MANUAL,
            'locked_at' => now(),
        ])->save();

        $this->auditLogger->log($member, 'savings.month.locked', $month, [
            'period' => $month->period,
            'target_amount' => $month->target_amount === null ? null : (string) $month->target_amount,
            'global_minimum' => $globalMinimum,
            'saved_amount' => $month->savedAmount(),
        ]);

        $monthName = $month->monthName();
        $formattedSaved = InAppNotifier::formatNaira($month->savedAmount());

        $this->notifier->notify(
            recipient: $member,
            event: 'savings_month_locked',
            category: 'savings',
            title: "{$monthName} savings locked",
            message: "Your {$monthName} savings of {$formattedSaved} has been locked.",
            data: [
                'savings_month_id' => $month->id,
                'period' => $month->period,
                'saved_amount' => $month->savedAmount(),
            ],
        );

        return $month->refresh();
    }
}
