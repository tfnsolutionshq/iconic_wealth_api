<?php

declare(strict_types=1);

namespace App\Actions\Wallet;

use App\Enums\WalletTransactionStatus;
use App\Enums\WalletTransactionType;
use App\Exceptions\SavingsContributionNotFoundException;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\PaystackService;

final class VerifyWalletFundingAction
{
    private const FAILURE_STATES = ['failed', 'reversed', 'abandoned'];

    public function __construct(
        private readonly PaystackService $paystack,
        private readonly ConfirmWalletFundingAction $confirm,
    ) {
    }

    public function execute(User $member, string $reference): WalletTransaction
    {
        $transaction = WalletTransaction::query()
            ->where('member_id', $member->getKey())
            ->where('reference', $reference)
            ->where('type', WalletTransactionType::TOPUP->value)
            ->first();

        if ($transaction === null) {
            throw new SavingsContributionNotFoundException();
        }

        if ($transaction->status === WalletTransactionStatus::COMPLETED) {
            return $transaction;
        }

        $data = $this->paystack->verify($reference);
        $state = is_string($data['status'] ?? null) ? $data['status'] : null;
        $gatewayReference = isset($data['reference']) ? (string) $data['reference'] : null;

        if ($state === 'success') {
            return $this->confirm->confirm($transaction, $data);
        }

        if (in_array($state, self::FAILURE_STATES, true)) {
            return $this->confirm->fail($transaction, $gatewayReference);
        }

        return $transaction;
    }
}
