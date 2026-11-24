<?php

declare(strict_types=1);

namespace App\Actions\Savings;

use App\Contracts\Payments\PaymentGateway;
use App\DataTransferObjects\Savings\SavingsContributionResult;
use App\Enums\SavingsContributionStatus;
use App\Enums\SavingsMonthStatus;
use App\Exceptions\InvalidContributionAmountException;
use App\Exceptions\SavingsCycleNotStartedException;
use App\Models\SavingsContribution;
use App\Models\SavingsMonth;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\SavingsPeriodResolver;
use App\Services\SavingsReferenceGenerator;
use App\Services\SavingsSettings;
use App\Support\SavingsCycle;
use Illuminate\Support\Facades\DB;

/**
 * Records a member's savings payment against their current savings month.
 *
 * Setting a personal target is optional: members can contribute directly into
 * their active or next sequential month without setting a target first.
 * Catch-up months require a one-time net payment of at least the global minimum.
 */
final class RecordSavingsContributionAction
{
    public function __construct(
        private readonly SavingsPeriodResolver $periods,
        private readonly SavingsSettings $settings,
        private readonly PaymentGateway $gateway,
        private readonly SavingsReferenceGenerator $references,
        private readonly AuditLogger $auditLogger,
        private readonly AllocateSavingsContributionAction $allocator,
    ) {
    }

    public function execute(User $member, string $amount, ?string $channel = null): SavingsContributionResult
    {
        $month = $this->periods->activeMonth($member);

        if ($month === null) {
            [$targetYear, $targetMonthNum] = $this->periods->startPeriod($member);
        } else {
            $targetYear = (int) $month->year;
            $targetMonthNum = (int) $month->month;
        }

        if ($targetYear > (int) now()->format('Y')) {
            throw new SavingsCycleNotStartedException($targetYear);
        }

        $charge = bcadd($this->settings->platformChargePerPayment($this->settings->yearForMember($member)), '0', 2);
        $gross = bcadd($amount, '0', 2);
        $net = bcsub($gross, $charge, 2);

        if (bccomp($net, '0', 2) <= 0) {
            throw new InvalidContributionAmountException($charge);
        }

        if ($this->periods->isCatchUpMonth($member, $targetYear, $targetMonthNum)) {
            $globalMinimum = bcadd($this->settings->minimumPerPayment($this->settings->yearForMember($member)), '0', 2);

            if (bccomp($net, $globalMinimum, 2) < 0) {
                throw new InvalidContributionAmountException(
                    $charge,
                    "Catch-up payments require at least {$globalMinimum} net (after the {$charge} platform charge)."
                );
            }
        }

        $reference = $this->references->generate();
        $result = $this->gateway->charge($member, $reference, $gross);

        $status = $result->settled
            ? SavingsContributionStatus::CONFIRMED
            : SavingsContributionStatus::PENDING;

        $contribution = DB::transaction(function () use (
            $member,
            $month,
            $targetYear,
            $targetMonthNum,
            $gross,
            $charge,
            $net,
            $channel,
            $reference,
            $result,
            $status
        ): SavingsContribution {
            if ($month === null) {
                $month = SavingsMonth::query()->firstOrCreate(
                    [
                        'member_id' => $member->getKey(),
                        'year' => $targetYear,
                        'month' => $targetMonthNum,
                    ],
                    [
                        'period' => SavingsCycle::periodKey($targetYear, $targetMonthNum),
                        'target_amount' => null,
                        'status' => SavingsMonthStatus::OPEN,
                        'target_set_at' => null,
                    ]
                );
            } elseif ($month->status === SavingsMonthStatus::AWAITING_TARGET) {
                $month->forceFill(['status' => SavingsMonthStatus::OPEN])->save();
            }

            $contribution = SavingsContribution::query()->create([
                'member_id' => $member->getKey(),
                'savings_month_id' => $month->getKey(),
                'reference' => $reference,
                'amount' => $gross,
                'platform_charge' => $charge,
                'net_amount' => $net,
                'channel' => $channel ?? $this->gateway->name(),
                'status' => $status,
                'gateway_reference' => $result->gatewayReference,
                'confirmed_at' => $result->settled ? now() : null,
            ]);

            $this->auditLogger->log($member, 'savings.contribution.recorded', $contribution, [
                'period' => $month->period,
                'reference' => $reference,
                'amount' => $gross,
                'platform_charge' => $charge,
                'net_amount' => $net,
                'status' => $status->value,
            ]);

            if ($status === SavingsContributionStatus::CONFIRMED) {
                $contribution = $this->allocator->execute($contribution);
            }

            return $contribution->load('savingsMonth');
        });

        return new SavingsContributionResult(
            contribution: $contribution,
            payment: $result->settled ? null : $result,
        );
    }
}
