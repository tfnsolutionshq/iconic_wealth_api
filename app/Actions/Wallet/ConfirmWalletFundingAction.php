<?php

declare(strict_types=1);

namespace App\Actions\Wallet;

use App\Enums\NotificationEvent;
use App\Enums\WalletTransactionStatus;
use App\Models\WalletTransaction;
use App\Services\AuditLogger;
use App\Services\InAppNotifier;
use Illuminate\Support\Facades\DB;

final class ConfirmWalletFundingAction
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly InAppNotifier $notifier,
    ) {
    }

    public function confirm(WalletTransaction $transaction, ?string $gatewayReference = null, string $source = 'verify'): WalletTransaction
    {
        return DB::transaction(function () use ($transaction, $gatewayReference, $source): WalletTransaction {
            $transaction = WalletTransaction::query()->lockForUpdate()->findOrFail($transaction->getKey());

            if ($transaction->status === WalletTransactionStatus::COMPLETED) {
                return $transaction;
            }

            $transaction->forceFill([
                'status' => WalletTransactionStatus::COMPLETED,
                'gateway_reference' => $gatewayReference ?? $transaction->gateway_reference,
                'completed_at' => now(),
            ])->save();

            $transaction->wallet()->increment('balance', $transaction->amount);

            $this->auditLogger->log($transaction->member, 'wallet.topup.confirmed', $transaction, [
                'reference' => $transaction->reference,
                'amount' => $transaction->amount,
                'source' => $source,
            ]);

            if ($transaction->member !== null) {
                $formatted = InAppNotifier::formatNaira((string) $transaction->amount);
                $this->notifier->notify(
                    recipient: $transaction->member,
                    event: NotificationEvent::PAYMENT_RECEIVED->value,
                    category: 'wallet',
                    title: 'Wallet funded',
                    message: "{$formatted} added to your wallet.",
                    data: [
                        'reference' => $transaction->reference,
                        'amount' => (string) $transaction->amount,
                    ],
                    settingEvent: NotificationEvent::PAYMENT_RECEIVED,
                );
            }

            return $transaction;
        });
    }

    public function fail(WalletTransaction $transaction, ?string $gatewayReference = null, string $source = 'verify'): WalletTransaction
    {
        return DB::transaction(function () use ($transaction, $gatewayReference, $source): WalletTransaction {
            $transaction = WalletTransaction::query()->lockForUpdate()->findOrFail($transaction->getKey());

            if ($transaction->status === WalletTransactionStatus::COMPLETED) {
                return $transaction;
            }

            $transaction->forceFill([
                'status' => WalletTransactionStatus::FAILED,
                'gateway_reference' => $gatewayReference ?? $transaction->gateway_reference,
            ])->save();

            $this->auditLogger->log($transaction->member, 'wallet.topup.failed', $transaction, [
                'reference' => $transaction->reference,
                'amount' => $transaction->amount,
                'source' => $source,
            ]);

            if ($transaction->member !== null) {
                $formatted = InAppNotifier::formatNaira((string) $transaction->amount);
                $this->notifier->notify(
                    recipient: $transaction->member,
                    event: NotificationEvent::PAYMENT_FAILED->value,
                    category: 'wallet',
                    title: 'Wallet funding failed',
                    message: "Your {$formatted} wallet top-up was not successful.",
                    data: [
                        'reference' => $transaction->reference,
                        'amount' => (string) $transaction->amount,
                    ],
                    settingEvent: NotificationEvent::PAYMENT_FAILED,
                );
            }

            return $transaction;
        });
    }
}
