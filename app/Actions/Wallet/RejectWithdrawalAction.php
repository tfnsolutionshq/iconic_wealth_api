<?php

declare(strict_types=1);

namespace App\Actions\Wallet;

use App\Enums\WalletTransactionStatus;
use App\Exceptions\InvalidWalletTransactionStatusException;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\AuditLogger;
use App\Services\InAppNotifier;
use Illuminate\Support\Facades\DB;

final class RejectWithdrawalAction
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly InAppNotifier $notifier,
    ) {
    }

    public function execute(User $admin, WalletTransaction $transaction, ?string $reason = null): WalletTransaction
    {
        if ($transaction->status !== WalletTransactionStatus::PENDING) {
            throw new InvalidWalletTransactionStatusException($transaction->status->value);
        }

        return DB::transaction(function () use ($admin, $transaction, $reason): WalletTransaction {
            $transaction = WalletTransaction::query()->lockForUpdate()->findOrFail($transaction->getKey());

            if ($transaction->status !== WalletTransactionStatus::PENDING) {
                throw new InvalidWalletTransactionStatusException($transaction->status->value);
            }

            $transaction->forceFill([
                'status' => WalletTransactionStatus::FAILED,
                'note' => $reason ?? $transaction->note,
            ])->save();

            $this->auditLogger->log($admin, 'wallet.withdrawal.rejected', $transaction, [
                'reference' => $transaction->reference,
                'amount' => $transaction->amount,
                'member_id' => $transaction->member_id,
                'reason' => $reason,
            ]);

            if ($transaction->member !== null) {
                $formatted = InAppNotifier::formatNaira((string) $transaction->amount);
                $suffix = $reason ? " Reason: {$reason}" : '';
                $this->notifier->notify(
                    recipient: $transaction->member,
                    event: 'withdrawal_rejected',
                    category: 'wallet',
                    title: 'Withdrawal rejected',
                    message: "Your withdrawal request for {$formatted} was rejected.{$suffix}",
                    data: [
                        'reference' => $transaction->reference,
                        'amount' => (string) $transaction->amount,
                        'reason' => $reason,
                    ],
                );
            }

            return $transaction;
        });
    }
}
