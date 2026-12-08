<?php

declare(strict_types=1);

namespace App\Actions\Savings;

use App\Enums\BankTransferStatus;
use App\Enums\SavingsContributionStatus;
use App\Enums\SavingsLockType;
use App\Enums\SavingsMonthStatus;
use App\Models\BankTransferPayment;
use App\Models\SavingsMonth;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\InAppNotifier;
use App\Services\SavingsPeriodResolver;
use App\Services\SavingsSettings;
use App\Support\SavingsCycle;
use DateTimeInterface;
use Illuminate\Support\Collection;

/**
 * Closes every savings month whose deadline has passed.
 *
 * A month that has saved at least the cycle minimum (e.g. 10,000) is locked;
 * one below it is closed as defaulted unless the member is still catching up.
 * Closed months with no record at all are then recorded as defaulted.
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
        $awaitingTransfers = $this->transfersAwaitingApproval();

        foreach ($months as $savingsMonth) {
            // The member paid by bank transfer before the deadline and an admin has yet to approve it
            if ($awaitingTransfers->get((string) $savingsMonth->getKey())?->contains(
                fn (BankTransferPayment $payment): bool => $payment->marked_paid_at->lt($savingsMonth->deadline())
            )) {
                continue;
            }

            $globalMinimum = $this->settings->minimumPerPayment((int) $savingsMonth->year);
            if ($savingsMonth->minimumMet($globalMinimum)) {
                $status = SavingsMonthStatus::LOCKED;
            } elseif ($savingsMonth->member !== null && $this->periods->isProtectedFromDefault(
                $savingsMonth->member,
                (int) $savingsMonth->year,
                (int) $savingsMonth->month,
                $now
            )) {
                // Members still catching up are not defaulted before 5 December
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

        $defaulted += $this->recordSkippedMonths($now);

        return ['locked' => $locked, 'defaulted' => $defaulted];
    }

    /**
     * Bank transfers the member has marked as paid that an admin has not yet
     * approved, grouped by the savings month they were made for.
     *
     * @return Collection<string, Collection<int, BankTransferPayment>>
     */
    private function transfersAwaitingApproval(): Collection
    {
        return BankTransferPayment::query()
            ->where('status', BankTransferStatus::AWAITING_APPROVAL->value)
            ->whereNotNull('marked_paid_at')
            ->with('contribution:id,savings_month_id')
            ->get()
            ->filter(fn (BankTransferPayment $payment): bool => $payment->contribution !== null)
            ->groupBy(fn (BankTransferPayment $payment): string => (string) $payment->contribution->savings_month_id);
    }

    /**
     * Creates a defaulted record for every closed month a member never paid
     * into, from their first month of the year (January once they have been
     * in sync in an earlier year).
     */
    private function recordSkippedMonths(DateTimeInterface $now): int
    {
        [$year, $lastClosed] = SavingsCycle::previousPeriod(...$this->periods->firstOpenPeriod($now));

        $members = User::query()
            ->members()
            ->active()
            ->whereHas('savingsMonths', fn ($query) => $query->whereIn('year', [$year - 1, $year]))
            ->get();

        $recorded = 0;

        foreach ($members as $member) {
            $isSynced = $this->periods->isSynced($member);

            if (! $isSynced && $this->periods->isProtectedFromDefault($member, $year, $lastClosed, $now)) {
                continue;
            }

            $existing = $member->savingsMonths()->where('year', $year)->pluck('month');
            $continuing = $isSynced && $member->savingsMonths()->where('year', $year - 1)->exists();
            $from = $continuing ? SavingsCycle::FIRST_MONTH : $existing->min();

            if ($from === null) {
                continue;
            }

            for ($number = (int) $from; $number <= $lastClosed; $number++) {
                if ($existing->contains($number)) {
                    continue;
                }

                $month = SavingsMonth::query()->create([
                    'member_id' => $member->getKey(),
                    'year' => $year,
                    'month' => $number,
                    'status' => SavingsMonthStatus::DEFAULTED,
                    'lock_type' => SavingsLockType::AUTO,
                    'locked_at' => $now,
                ]);

                $this->auditLogger->log(null, 'savings.month.auto-closed', $month, [
                    'period' => $month->period,
                    'status' => SavingsMonthStatus::DEFAULTED->value,
                    'saved_amount' => '0.00',
                ]);

                $recorded++;
            }
        }

        return $recorded;
    }
}
