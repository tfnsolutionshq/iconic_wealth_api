<?php

declare(strict_types=1);

namespace App\Actions\Savings;

use App\Enums\SavingsContributionStatus;
use App\Models\SavingsContribution;
use App\Services\AuditLogger;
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
    ) {
    }

    public function confirm(
        SavingsContribution $contribution,
        ?string $gatewayReference = null,
        string $source = 'verify',
    ): SavingsContribution {
        return DB::transaction(function () use ($contribution, $gatewayReference, $source): SavingsContribution {
            $contribution = $this->lock($contribution);

            if ($contribution->status !== SavingsContributionStatus::PENDING) {
                return $contribution->load('savingsMonth');
            }

            if ($gatewayReference !== null) {
                $contribution->forceFill([
                    'gateway_reference' => $gatewayReference,
                ])->save();
            }

            $contribution = $this->allocator->execute($contribution);

            $this->auditLogger->log($contribution->member, 'savings.contribution.confirmed', $contribution, [
                'reference' => $contribution->reference,
                'amount' => $contribution->amount,
                'net_amount' => $contribution->net_amount,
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
