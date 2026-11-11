<?php

declare(strict_types=1);

namespace App\Actions\Savings;

use App\Enums\SavingsContributionStatus;
use App\Enums\SavingsLockType;
use App\Enums\SavingsMonthStatus;
use App\Models\SavingsContribution;
use App\Models\SavingsMonth;
use App\Services\AuditLogger;
use App\Services\SavingsReferenceGenerator;
use App\Support\SavingsCycle;
use Illuminate\Support\Facades\DB;

/**
 * Distributes a confirmed savings contribution across months in a waterfall.
 *
 * The platform charge is deducted once on the transaction (parent contribution).
 * The net amount fills the current active month up to its target amount.
 * Any spillover automatically opens sequential subsequent months (inheriting
 * the target) and fills them in order until the payment is fully exhausted.
 */
final class AllocateSavingsContributionAction
{
    public function __construct(
        private readonly SavingsReferenceGenerator $references,
        private readonly AuditLogger $auditLogger,
    ) {
    }

    public function execute(SavingsContribution $parentContribution): SavingsContribution
    {
        return DB::transaction(function () use ($parentContribution): SavingsContribution {
            /** @var SavingsContribution $parentContribution */
            $parentContribution = SavingsContribution::query()
                ->lockForUpdate()
                ->findOrFail($parentContribution->getKey());

            $member = $parentContribution->member;
            $startingMonth = $parentContribution->savingsMonth;

            if ($startingMonth === null || $startingMonth->target_amount === null) {
                $parentContribution->forceFill([
                    'status' => SavingsContributionStatus::CONFIRMED,
                    'confirmed_at' => now(),
                ])->save();

                return $parentContribution;
            }

            $targetAmount = (string) $startingMonth->target_amount;
            $charge = (string) $parentContribution->platform_charge;
            $remainingNet = (string) $parentContribution->net_amount;
            $totalNet = $remainingNet;

            $currentMonth = $startingMonth;

            // 1. Calculate how much the starting month still needs from other confirmed contributions
            $alreadySavedInCurrent = (string) SavingsContribution::query()
                ->where('savings_month_id', $currentMonth->getKey())
                ->where('id', '!=', $parentContribution->getKey())
                ->where('status', SavingsContributionStatus::CONFIRMED->value)
                ->sum('net_amount');

            $alreadySavedInCurrent = bcadd($alreadySavedInCurrent, '0', 2);
            $neededInCurrent = bcsub($targetAmount, $alreadySavedInCurrent, 2);

            if (bccomp($neededInCurrent, '0', 2) < 0) {
                $neededInCurrent = '0.00';
            }

            $allocToCurrent = '0.00';

            if (bccomp($neededInCurrent, '0', 2) > 0) {
                $allocToCurrent = bccomp($remainingNet, $neededInCurrent, 2) >= 0
                    ? $neededInCurrent
                    : $remainingNet;
            } elseif ($currentMonth->month >= SavingsCycle::LAST_MONTH) {
                $allocToCurrent = $remainingNet;
            }

            if (bccomp($allocToCurrent, '0', 2) > 0) {
                $parentContribution->forceFill([
                    'savings_month_id' => $currentMonth->getKey(),
                    'net_amount' => $allocToCurrent,
                    'amount' => bcadd($allocToCurrent, $charge, 2),
                    'status' => SavingsContributionStatus::CONFIRMED,
                    'confirmed_at' => now(),
                ])->save();

                $totalInCurrent = bcadd($alreadySavedInCurrent, $allocToCurrent, 2);

                // Only auto-lock if there is further spillover remaining to advance into subsequent months
                if (bccomp($remainingNet, $allocToCurrent, 2) > 0 && bccomp($totalInCurrent, $targetAmount, 2) >= 0 && $currentMonth->month < SavingsCycle::LAST_MONTH) {
                    $currentMonth->forceFill([
                        'status' => SavingsMonthStatus::LOCKED,
                        'lock_type' => SavingsLockType::AUTO,
                        'locked_at' => now(),
                    ])->save();
                }

                $remainingNet = bcsub($remainingNet, $allocToCurrent, 2);
            } else {
                // Current month was already completed before this payment.
                // Reset parent net_amount temporarily to 0 until assigned to the next month.
                $parentContribution->forceFill([
                    'net_amount' => '0.00',
                    'amount' => $charge,
                    'status' => SavingsContributionStatus::CONFIRMED,
                    'confirmed_at' => now(),
                ])->save();
            }

            // 2. Spill remaining funds across subsequent months
            $parentAssigned = bccomp($allocToCurrent, '0', 2) > 0;

            while (bccomp($remainingNet, '0', 2) > 0) {
                [$nextYear, $nextMonthNum] = SavingsCycle::nextPeriod(
                    (int) $currentMonth->year,
                    (int) $currentMonth->month
                );

                // Stop at November of the current cycle
                if ($nextYear > (int) $currentMonth->year || $nextMonthNum > SavingsCycle::LAST_MONTH) {
                    break;
                }

                /** @var SavingsMonth $nextMonth */
                $nextMonth = SavingsMonth::query()->firstOrCreate(
                    [
                        'member_id' => $member->getKey(),
                        'year' => $nextYear,
                        'month' => $nextMonthNum,
                    ],
                    [
                        'period' => SavingsCycle::periodKey($nextYear, $nextMonthNum),
                        'target_amount' => $targetAmount,
                        'status' => SavingsMonthStatus::OPEN,
                        'target_set_at' => now(),
                    ]
                );

                if ($nextMonth->target_amount === null) {
                    $nextMonth->forceFill([
                        'target_amount' => $targetAmount,
                        'target_set_at' => now(),
                    ])->save();
                }

                $nextAlreadySaved = (string) SavingsContribution::query()
                    ->where('savings_month_id', $nextMonth->getKey())
                    ->where('id', '!=', $parentContribution->getKey())
                    ->where('status', SavingsContributionStatus::CONFIRMED->value)
                    ->sum('net_amount');

                $nextAlreadySaved = bcadd($nextAlreadySaved, '0', 2);
                $nextNeeded = bcsub((string) $nextMonth->target_amount, $nextAlreadySaved, 2);

                if (bccomp($nextNeeded, '0', 2) < 0) {
                    $nextNeeded = '0.00';
                }

                if ($nextMonthNum < SavingsCycle::LAST_MONTH) {
                    $alloc = bccomp($remainingNet, $nextNeeded, 2) >= 0 ? $nextNeeded : $remainingNet;
                } else {
                    $alloc = $remainingNet;
                }

                if (bccomp($alloc, '0', 2) > 0) {
                    if (! $parentAssigned) {
                        $parentContribution->forceFill([
                            'savings_month_id' => $nextMonth->getKey(),
                            'net_amount' => $alloc,
                            'amount' => bcadd($alloc, $charge, 2),
                        ])->save();

                        $parentAssigned = true;
                    } else {
                        SavingsContribution::query()->create([
                            'member_id' => $member->getKey(),
                            'savings_month_id' => $nextMonth->getKey(),
                            'parent_id' => $parentContribution->getKey(),
                            'reference' => $this->references->generate(),
                            'amount' => $alloc,
                            'platform_charge' => '0.00',
                            'net_amount' => $alloc,
                            'channel' => $parentContribution->channel,
                            'status' => SavingsContributionStatus::CONFIRMED,
                            'gateway_reference' => $parentContribution->gateway_reference,
                            'confirmed_at' => now(),
                        ]);
                    }

                    $totalInNext = bcadd($nextAlreadySaved, $alloc, 2);

                    // Only auto-lock if there is further spillover remaining beyond this month
                    if (bccomp($remainingNet, $alloc, 2) > 0 && bccomp($totalInNext, (string) $nextMonth->target_amount, 2) >= 0 && $nextMonthNum < SavingsCycle::LAST_MONTH) {
                        $nextMonth->forceFill([
                            'status' => SavingsMonthStatus::LOCKED,
                            'lock_type' => SavingsLockType::AUTO,
                            'locked_at' => now(),
                        ])->save();
                    }

                    $remainingNet = bcsub($remainingNet, $alloc, 2);
                }

                $currentMonth = $nextMonth;
            }

            // 3. Any excess past November remains in the last month
            if (bccomp($remainingNet, '0', 2) > 0) {
                $lastContribution = SavingsContribution::query()
                    ->where('savings_month_id', $currentMonth->getKey())
                    ->where(fn ($q) => $q->where('id', $parentContribution->getKey())->orWhere('parent_id', $parentContribution->getKey()))
                    ->latest()
                    ->first();

                if ($lastContribution !== null) {
                    $lastContribution->forceFill([
                        'net_amount' => bcadd((string) $lastContribution->net_amount, $remainingNet, 2),
                        'amount' => bcadd((string) $lastContribution->amount, $remainingNet, 2),
                    ])->save();
                }
            }

            $this->auditLogger->log($member, 'savings.contribution.waterfall_allocated', $parentContribution, [
                'reference' => $parentContribution->reference,
                'total_net' => $totalNet,
                'platform_charge' => $charge,
                'starting_month' => $startingMonth->period,
                'ending_month' => $currentMonth->period,
            ]);

            return $parentContribution->fresh(['savingsMonth', 'children.savingsMonth']);
        });
    }
}
