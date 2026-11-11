<?php

declare(strict_types=1);

namespace App\Actions\Savings;

use App\Contracts\Payments\PaymentGateway;
use App\DataTransferObjects\Savings\SavingsContributionResult;
use App\Enums\SavingsContributionStatus;
use App\Exceptions\InvalidContributionAmountException;
use App\Exceptions\SavingsTargetRequiredException;
use App\Models\SavingsContribution;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\SavingsPeriodResolver;
use App\Services\SavingsReferenceGenerator;
use App\Services\SavingsSettings;
use Illuminate\Support\Facades\DB;

/**
 * Records a member's savings payment against their current savings month.
 *
 * The platform charge is deducted from the payment: a member paying 15,100
 * with a 100 charge is credited 15,000. Paystack returns a pending payment
 * instruction; the contribution is only confirmed — and the amount only
 * credited to the month — once the gateway confirms it through the webhook
 * or the verify endpoint.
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

        if ($month === null || $month->target_amount === null) {
            throw new SavingsTargetRequiredException();
        }

        $charge = bcadd($this->settings->platformChargePerPayment(), '0', 2);
        $gross = bcadd($amount, '0', 2);
        $net = bcsub($gross, $charge, 2);

        if (bccomp($net, '0', 2) <= 0) {
            throw new InvalidContributionAmountException($charge);
        }

        $reference = $this->references->generate();
        $result = $this->gateway->charge($member, $reference, $gross);

        $status = $result->settled
            ? SavingsContributionStatus::CONFIRMED
            : SavingsContributionStatus::PENDING;

        $contribution = DB::transaction(function () use (
            $member,
            $month,
            $gross,
            $charge,
            $net,
            $channel,
            $reference,
            $result,
            $status
        ): SavingsContribution {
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
