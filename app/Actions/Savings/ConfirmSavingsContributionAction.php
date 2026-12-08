<?php

declare(strict_types=1);

namespace App\Actions\Savings;

use App\Enums\NotificationEvent;
use App\Enums\SavingsContributionStatus;
use App\Models\SavingsContribution;
use App\Services\AuditLogger;
use App\Services\InAppNotifier;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Settles a pending savings contribution once the payment gateway has
 * confirmed (or failed) the payment.
 *
 * Confirmation is idempotent: replaying a webhook or re-verifying an already
 * settled contribution never credits the member twice.
 */
final class ConfirmSavingsContributionAction
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly AllocateSavingsContributionAction $allocator,
        private readonly InAppNotifier $notifier,
    ) {
    }

    public function confirm(
        SavingsContribution $contribution,
        ?string $gatewayReference = null,
        string $source = 'verify',
        ?CarbonInterface $asOf = null,
    ): SavingsContribution {
        return DB::transaction(function () use ($contribution, $gatewayReference, $source, $asOf): SavingsContribution {
            $contribution = $this->lock($contribution);

            if ($contribution->status !== SavingsContributionStatus::PENDING) {
                return $contribution->load('savingsMonth');
            }

            if ($gatewayReference !== null) {
                $contribution->forceFill([
                    'gateway_reference' => $gatewayReference,
                ])->save();
            }

            $paid = (string) $contribution->amount;
            $paidNet = (string) $contribution->net_amount;

            $contribution = $this->allocator->execute($contribution, $asOf);

            $this->auditLogger->log($contribution->member, 'savings.contribution.confirmed', $contribution, [
                'reference' => $contribution->reference,
                'amount' => $paid,
                'net_amount' => $paidNet,
                'status' => SavingsContributionStatus::CONFIRMED->value,
                'source' => $source,
            ]);

            return $contribution->load('savingsMonth');
        });
    }

    public function fail(
        SavingsContribution $contribution,
        ?string $gatewayReference = null,
        string $source = 'verify',
    ): SavingsContribution {
        return DB::transaction(function () use ($contribution, $gatewayReference, $source): SavingsContribution {
            $contribution = $this->lock($contribution);

            if ($contribution->status !== SavingsContributionStatus::PENDING) {
                return $contribution->load('savingsMonth');
            }

            $contribution->forceFill([
                'status' => SavingsContributionStatus::FAILED,
                'gateway_reference' => $gatewayReference ?? $contribution->gateway_reference,
            ])->save();

            $this->auditLogger->log($contribution->member, 'savings.contribution.failed', $contribution, [
                'reference' => $contribution->reference,
                'amount' => $contribution->amount,
                'status' => SavingsContributionStatus::FAILED->value,
                'source' => $source,
            ]);

            if ($contribution->member !== null) {
                $monthName = $contribution->savingsMonth?->monthName() ?? 'savings';
                $formatted = InAppNotifier::formatNaira((string) $contribution->amount);

                $this->notifier->notify(
                    recipient: $contribution->member,
                    event: NotificationEvent::PAYMENT_FAILED->value,
                    category: 'savings',
                    title: 'Payment failed',
                    message: "Your {$formatted} payment for {$monthName} savings was not successful.",
                    data: [
                        'contribution_id' => $contribution->id,
                        'reference' => $contribution->reference,
                        'amount' => (string) $contribution->amount,
                        'period' => $contribution->savingsMonth?->period,
                    ],
                    settingEvent: NotificationEvent::PAYMENT_FAILED,
                );
            }

            return $contribution->load('savingsMonth');
        });
    }

    private function lock(SavingsContribution $contribution): SavingsContribution
    {
        return SavingsContribution::query()
            ->lockForUpdate()
            ->findOrFail($contribution->getKey());
    }
}
