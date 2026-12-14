<?php

declare(strict_types=1);

namespace App\Actions\Savings;

use App\Enums\NotificationEvent;
use App\Enums\SavingsContributionStatus;
use App\Enums\SavingsLockType;
use App\Enums\SavingsMonthStatus;
use App\Models\SavingsContribution;
use App\Models\SavingsMonth;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\InAppNotifier;
use App\Services\SavingsPeriodResolver;
use App\Services\SavingsSettings;
use App\Support\SavingsCycle;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Settles a confirmed savings contribution onto the member's savings months.
 *
 * A member in sync saves into the month the payment was made for, which stays
 * open until locked manually or on the cycle's lock day of the following month.
 *
 * A member catching up has the payment split from January onwards: each past
 * month takes up to the cycle minimum and locks when it reaches it, and
 * whatever is left goes to the current month. The original contribution keeps
 * the platform charge and the first share; later shares are child records.
 *
 * "Now" is normally the moment of settlement. A payment the member made earlier
 * but that was only approved later (a manual bank transfer) passes $asOf, the
 * moment the member paid, so the split and the payment date follow when they
 * actually paid rather than when it was approved.
 */
final class AllocateSavingsContributionAction
{
    public function __construct(
        private readonly SavingsPeriodResolver $periods,
        private readonly SavingsSettings $settings,
        private readonly AuditLogger $auditLogger,
        private readonly InAppNotifier $notifier,
    ) {
    }

    public function execute(SavingsContribution $contribution, ?CarbonInterface $asOf = null): SavingsContribution
    {
        $at = $asOf ?? now();

        return DB::transaction(function () use ($contribution, $asOf, $at): SavingsContribution {
            /** @var SavingsContribution $contribution */
            $contribution = SavingsContribution::query()
                ->lockForUpdate()
                ->findOrFail($contribution->getKey());

            // Serialises concurrent confirmations so two payments never fill the same gap
            $member = User::query()->lockForUpdate()->find($contribution->member_id);

            $contribution->forceFill([
                'status' => SavingsContributionStatus::CONFIRMED,
                'confirmed_at' => $at,
            ])->save();

            $month = $contribution->savingsMonth;

            if ($month === null || $member === null) {
                return $contribution->fresh(['savingsMonth']);
            }

            $total = (string) $contribution->net_amount;

            $isCatchingUp = $this->periods->isCatchUpOpen((int) $month->year, $asOf)
                && ! $this->periods->isSynced($member, $contribution->getKey());

            $months = $isCatchingUp
                ? $this->splitAcrossMonths($member, $contribution, (int) $month->year, $at)
                : collect([$month]);

            $this->notify($member, $contribution->refresh(), $months, $total);

            return $contribution->fresh(['savingsMonth']);
        });
    }

    /**
     * @return Collection<int, SavingsMonth> the months that received money
     */
    private function splitAcrossMonths(User $member, SavingsContribution $contribution, int $year, CarbonInterface $at): Collection
    {
        $current = min((int) $at->format('n'), SavingsCycle::LAST_MONTH);
        $minimum = $this->settings->minimumPerPayment($year);
        $remaining = (string) $contribution->net_amount;
        $shares = [];

        for ($number = SavingsCycle::FIRST_MONTH; $number <= $current; $number++) {
            if (bccomp($remaining, '0', 2) <= 0) {
                break;
            }

            $month = $this->openMonth($member, $year, $number);

            // The current month takes everything left and stays open
            if ($number === $current) {
                $shares[] = ['month' => $month, 'amount' => $remaining, 'fills' => false];
                break;
            }

            if ($month->status === SavingsMonthStatus::LOCKED) {
                continue;
            }

            $saved = bcadd((string) $month->contributions()
                ->where('status', SavingsContributionStatus::CONFIRMED->value)
                ->whereKeyNot($contribution->getKey())
                ->sum('net_amount'), '0', 2);
            $needed = bcsub($minimum, $saved, 2);

            if (bccomp($needed, '0', 2) <= 0) {
                $this->lock($member, $month, $contribution, $at);

                continue;
            }

            $share = bccomp($remaining, $needed, 2) >= 0 ? $needed : $remaining;
            $shares[] = ['month' => $month, 'amount' => $share, 'fills' => bccomp($share, $needed, 2) === 0];
            $remaining = bcsub($remaining, $share, 2);
        }

        foreach ($shares as $index => $share) {
            $this->recordShare($contribution, $share['month'], $share['amount'], $index);

            if ($share['month']->status !== SavingsMonthStatus::LOCKED && $share['fills']) {
                $this->lock($member, $share['month'], $contribution, $at);
            } elseif ($share['month']->status !== SavingsMonthStatus::LOCKED) {
                $share['month']->forceFill(['status' => SavingsMonthStatus::OPEN])->save();
            }
        }

        if (count($shares) > 1) {
            $this->auditLogger->log($member, 'savings.contribution.split', $contribution, [
                'reference' => $contribution->reference,
                'allocations' => array_map(fn (array $share): array => [
                    'period' => $share['month']->period,
                    'amount' => $share['amount'],
                ], $shares),
            ]);
        }

        return collect(array_column($shares, 'month'));
    }

    private function openMonth(User $member, int $year, int $number): SavingsMonth
    {
        return SavingsMonth::query()->firstOrCreate(
            ['member_id' => $member->getKey(), 'year' => $year, 'month' => $number],
            [
                'period' => SavingsCycle::periodKey($year, $number),
                'status' => SavingsMonthStatus::OPEN,
            ]
        );
    }

    private function recordShare(SavingsContribution $contribution, SavingsMonth $month, string $amount, int $index): void
    {
        if ($index === 0) {
            $contribution->forceFill([
                'savings_month_id' => $month->getKey(),
                'net_amount' => $amount,
                'amount' => bcadd($amount, (string) $contribution->platform_charge, 2),
            ])->save();

            return;
        }

        SavingsContribution::query()->create([
            'member_id' => $contribution->member_id,
            'parent_id' => $contribution->getKey(),
            'savings_month_id' => $month->getKey(),
            'reference' => $contribution->reference.'-'.($index + 1),
            'amount' => $amount,
            'platform_charge' => '0.00',
            'net_amount' => $amount,
            'channel' => $contribution->channel,
            'status' => SavingsContributionStatus::CONFIRMED,
            'gateway_reference' => $contribution->gateway_reference,
            'confirmed_at' => $contribution->confirmed_at,
        ]);
    }

    private function lock(User $member, SavingsMonth $month, SavingsContribution $contribution, CarbonInterface $at): void
    {
        $month->forceFill([
            'status' => SavingsMonthStatus::LOCKED,
            'lock_type' => SavingsLockType::AUTO,
            'locked_at' => $at,
        ])->save();

        $this->auditLogger->log($member, 'savings.month.catch_up_locked', $month, [
            'period' => $month->period,
            'reference' => $contribution->reference,
            'saved_amount' => $month->savedAmount(),
        ]);
    }

    /**
     * @param  Collection<int, SavingsMonth>  $months
     */
    private function notify(User $member, SavingsContribution $contribution, Collection $months, string $total): void
    {
        $month = $contribution->savingsMonth;
        $monthName = $months->map(fn (SavingsMonth $item): string => $item->monthName())->join(', ', ' and ');
        $formattedAmount = InAppNotifier::formatNaira($total);

        $this->notifier->notify(
            recipient: $member,
            event: NotificationEvent::PAYMENT_RECEIVED->value,
            category: 'savings',
            title: 'Contribution recorded',
            message: "{$formattedAmount} added to {$monthName} savings.",
            data: [
                'contribution_id' => $contribution->id,
                'reference' => $contribution->reference,
                'savings_month_id' => $month->id,
                'period' => $month->period,
                'month_name' => $month->monthName(),
                'amount' => $total,
            ],
            settingEvent: NotificationEvent::PAYMENT_RECEIVED,
        );
    }
}
