<?php

declare(strict_types=1);

namespace App\Actions\Savings;

use App\Enums\SavingsContributionStatus;
use App\Exceptions\PaymentAmountMismatchException;
use App\Exceptions\SavingsContributionNotFoundException;
use App\Models\SavingsContribution;
use App\Models\User;
use App\Services\PaystackService;

/**
 * Confirms a member's pending contribution by asking Paystack for the current
 * state of the transaction. Used by the SPA once the member returns from the
 * hosted checkout.
 */
final class VerifySavingsContributionAction
{
    /**
     * Paystack transaction states that mean the payment will never settle.
     *
     * @var list<string>
     */
    private const FAILURE_STATES = ['failed', 'reversed', 'abandoned'];

    public function __construct(
        private readonly PaystackService $paystack,
        private readonly ConfirmSavingsContributionAction $confirm,
    ) {
    }

    public function execute(User $member, string $reference): SavingsContribution
    {
        $contribution = $member->savingsContributions()
            ->where('reference', $reference)
            ->first();

        if ($contribution === null) {
            throw new SavingsContributionNotFoundException();
        }

        // A bank transfer is settled by an admin, so there is no Paystack transaction to ask about
        // (decided by the transfer record, not the channel label, which a client can set freely)
        if ($contribution->status !== SavingsContributionStatus::PENDING
            || $contribution->bankTransfer()->exists()) {
            return $contribution->load('savingsMonth');
        }

        $transaction = $this->paystack->verify($reference);

        $gatewayReference = isset($transaction['reference'])
            ? (string) $transaction['reference']
            : null;
        $state = is_string($transaction['status'] ?? null) ? $transaction['status'] : null;

        if ($state === 'success') {
            $this->assertAmountMatches($contribution, $transaction);

            return $this->confirm->confirm($contribution, $gatewayReference);
        }

        if (in_array($state, self::FAILURE_STATES, true)) {
            return $this->confirm->fail($contribution, $gatewayReference);
        }

        return $contribution->load('savingsMonth');
    }

    /**
     * @param  array<string, mixed>  $transaction
     */
    private function assertAmountMatches(SavingsContribution $contribution, array $transaction): void
    {
        if (! PaystackService::chargeMatches($transaction, (string) $contribution->amount)) {
            throw new PaymentAmountMismatchException();
        }
    }
}
