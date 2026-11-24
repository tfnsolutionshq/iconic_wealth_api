<?php

declare(strict_types=1);

namespace App\Actions\Savings;

use App\Enums\NotificationEvent;
use App\Enums\SavingsContributionStatus;
use App\Models\PlatformSetting;
use App\Models\SavingsMonth;
use App\Services\InAppNotifier;
use App\Services\SavingsSettings;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * Dispatches in-app payment reminders for active savings months whose
 * closing deadline falls on one of the configured reminder days.
 */
final class SendPaymentDueRemindersAction
{
    public function __construct(
        private readonly SavingsSettings $settings,
        private readonly InAppNotifier $notifier,
    ) {
    }

    public function execute(?DateTimeInterface $now = null): int
    {
        $today = Carbon::instance($now ?? now())->startOfDay();
        $reminderDays = PlatformSetting::getReminder();

        if ($reminderDays === []) {
            return 0;
        }

        $months = SavingsMonth::query()
            ->active()
            ->whereHas('member', fn ($q) => $q->active())
            ->with('member')
            ->withSum(
                ['contributions as confirmed_total' => fn ($query) => $query->where(
                    'status',
                    SavingsContributionStatus::CONFIRMED->value
                )],
                'net_amount'
            )
            ->get();

        $sent = 0;

        foreach ($months as $savingsMonth) {
            if ($savingsMonth->member === null) {
                continue;
            }

            $globalMinimum = $this->settings->minimumPerPayment(
                $this->settings->yearForMember($savingsMonth->member)
            );

            $deadline = $savingsMonth->deadline();
            $daysLeft = (int) $today->diffInDays($deadline->copy()->startOfDay(), false);

            if (! in_array($daysLeft, $reminderDays, true)) {
                continue;
            }

            if ($savingsMonth->targetMet($globalMinimum)) {
                continue;
            }

            $monthName = $savingsMonth->monthName();
            $goal = $savingsMonth->effectiveGoal($globalMinimum);
            $saved = $savingsMonth->savedAmount();
            $remaining = $savingsMonth->remainingAmount($globalMinimum);

            $formattedRemaining = InAppNotifier::formatNaira($remaining);
            $formattedSaved = InAppNotifier::formatNaira($saved);
            $formattedGoal = InAppNotifier::formatNaira($goal);
            $closesOn = $deadline->format('D j M');

            $notification = $this->notifier->notify(
                recipient: $savingsMonth->member,
                event: NotificationEvent::PAYMENT_DUE_REMINDER->value,
                category: 'reminder',
                title: "{$formattedRemaining} to go to your {$monthName} target",
                message: "{$monthName} closes {$closesOn}. You’ve saved {$formattedSaved} of {$formattedGoal}.",
                data: [
                    'savings_month_id' => $savingsMonth->id,
                    'period' => $savingsMonth->period,
                    'month_name' => $monthName,
                    'remaining_amount' => $remaining,
                    'saved_amount' => $saved,
                    'goal_amount' => $goal,
                    'days_remaining' => $daysLeft,
                    'deadline' => $deadline->toIso8601String(),
                ],
                settingEvent: NotificationEvent::PAYMENT_DUE_REMINDER,
                dedupeKey: "payment_due_reminder:{$savingsMonth->id}:{$daysLeft}",
            );

            if ($notification !== null) {
                $sent++;
            }
        }

        return $sent;
    }
}
