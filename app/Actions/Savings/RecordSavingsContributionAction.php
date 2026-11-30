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
 * Setting a personal target is optional. The amount given is what the member
 * saves; the platform charge is added on top and charged at checkout. While a
 * member is catching up, each payment must be at least the cycle minimum.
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
        [$targetYear, $targetMonthNum] = $this->periods->startPeriod($member);

        if ($targetYear > (int) now()->format('Y')) {
            throw new SavingsCycleNotStartedException($targetYear);
        }

        $charge = bcadd($this->settings->platformChargePerPayment($targetYear), '0', 2);
        $net = bcadd($amount, '0', 2);
        $gross = bcadd($net, $charge, 2);

        if (bccomp($net, '0', 2) <= 0) {
            throw new InvalidContributionAmountException('The payment amount must be greater than zero.');
        }

        if ($this->periods->isCatchUpMonth($member, $targetYear, $targetMonthNum)) {
            $minimum = $this->settings->minimumPerPayment($targetYear);

            if (bccomp($net, $minimum, 2) < 0) {
                throw new InvalidContributionAmountException("Catch-up payments must be at least {$minimum}.");
            }
        }

        $reference = $this->references->generate();
        $result = $this->gateway->charge($member, $reference, $gross);

        $status = $result->settled
            ? SavingsContributionStatus::CONFIRMED
            : SavingsContributionStatus::PENDING;

        $contribution = DB::transaction(function () use (
            $member,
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

            if ($month->status !== SavingsMonthStatus::OPEN) {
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
