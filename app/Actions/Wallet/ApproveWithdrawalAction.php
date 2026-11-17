<?php

declare(strict_types=1);

namespace App\Actions\Wallet;

use App\Enums\NotificationEvent;
use App\Enums\WalletTransactionStatus;
use App\Exceptions\InsufficientWalletBalanceException;
use App\Exceptions\InvalidWalletTransactionStatusException;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\AuditLogger;
use App\Services\InAppNotifier;
use Illuminate\Support\Facades\DB;

final class ApproveWithdrawalAction
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly InAppNotifier $notifier,
    ) {
    }

    public function execute(User $admin, WalletTransaction $transaction): WalletTransaction
    {
        if ($transaction->status !== WalletTransactionStatus::PENDING) {
            throw new InvalidWalletTransactionStatusException($transaction->status->value);
        }

        return DB::transaction(function () use ($admin, $transaction): WalletTransaction {
            $transaction = WalletTransaction::query()->lockForUpdate()->findOrFail($transaction->getKey());

            if ($transaction->status !== WalletTransactionStatus::PENDING) {
                throw new InvalidWalletTransactionStatusException($transaction->status->value);
            }

            $wallet = $transaction->wallet()->lockForUpdate()->first();

            if (bccomp((string) $transaction->amount, (string) $wallet->balance, 2) > 0) {
                throw new InsufficientWalletBalanceException((string) $wallet->balance);
            }

            $wallet->decrement('balance', $transaction->amount);

            $transaction->forceFill([
                'status' => WalletTransactionStatus::COMPLETED,
                'completed_at' => now(),
            ])->save();

            $this->auditLogger->log($admin, 'wallet.withdrawal.approved', $transaction, [
                'reference' => $transaction->reference,
                'amount' => $transaction->amount,
                'member_id' => $transaction->member_id,
            ]);

            if ($transaction->member !== null) {
                $formatted = InAppNotifier::formatNaira((string) $transaction->amount);
                $this->notifier->notify(
                    recipient: $transaction->member,
                    event: 'withdrawal_approved',
                    category: 'wallet',
                    title: 'Withdrawal approved',
                    message: "Your withdrawal of {$formatted} has been approved.",
                    data: [
                        'reference' => $transaction->reference,
                        'amount' => (string) $transaction->amount,
                    ],
                    settingEvent: NotificationEvent::PAYOUT_READY,
                );
            }

            return $transaction;
        });
    }
}
