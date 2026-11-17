<?php

declare(strict_types=1);

namespace App\Actions\Wallet;

use App\Enums\WalletTransactionStatus;
use App\Enums\WalletTransactionType;
use App\Exceptions\InsufficientWalletBalanceException;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\AuditLogger;
use App\Services\InAppNotifier;
use App\Services\WalletReferenceGenerator;
use Illuminate\Support\Facades\DB;

final class RequestWithdrawalAction
{
    public function __construct(
        private readonly WalletReferenceGenerator $references,
        private readonly AuditLogger $auditLogger,
        private readonly InAppNotifier $notifier,
    ) {
    }

    public function execute(User $member, string $amount, ?string $note = null): WalletTransaction
    {
        return DB::transaction(function () use ($member, $amount, $note): WalletTransaction {
            $wallet = Wallet::query()
                ->lockForUpdate()
                ->firstOrCreate(
                    ['member_id' => $member->getKey()],
                    ['balance' => '0.00'],
                );

            if (bccomp($amount, (string) $wallet->balance, 2) > 0) {
                throw new InsufficientWalletBalanceException((string) $wallet->balance);
            }

            $transaction = WalletTransaction::query()->create([
                'wallet_id' => $wallet->getKey(),
                'member_id' => $member->getKey(),
                'reference' => $this->references->generate(),
                'type' => WalletTransactionType::WITHDRAWAL,
                'amount' => $amount,
                'status' => WalletTransactionStatus::PENDING,
                'note' => $note,
            ]);

            $this->auditLogger->log($member, 'wallet.withdrawal.requested', $transaction, [
                'reference' => $transaction->reference,
                'amount' => $amount,
            ]);

            $formatted = InAppNotifier::formatNaira($amount);
            $this->notifier->notify(
                recipient: $member,
                event: 'withdrawal_requested',
                category: 'wallet',
                title: 'Withdrawal requested',
                message: "Your withdrawal request for {$formatted} has been submitted.",
                data: [
                    'reference' => $transaction->reference,
                    'amount' => $amount,
                ],
            );

            return $transaction;
        });
    }
}
