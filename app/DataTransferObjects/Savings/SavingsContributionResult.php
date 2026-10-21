<?php

declare(strict_types=1);

namespace App\DataTransferObjects\Savings;

use App\Models\SavingsContribution;

/**
 * A recorded savings contribution together with the pending payment
 * instruction (when the gateway has not settled it yet).
 */
readonly class SavingsContributionResult
{
    public function __construct(
        public SavingsContribution $contribution,
        public ?PaymentChargeResult $payment = null,
    ) {
    }
}
