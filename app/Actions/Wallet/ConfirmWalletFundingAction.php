<?php

declare(strict_types=1);

namespace App\Actions\Wallet;

use App\Enums\NotificationEvent;
use App\Enums\WalletTransactionStatus;
use App\Enums\WalletTransactionType;
use App\Exceptions\WalletFundingMismatchException;
use App\Models\WalletTransaction;
use App\Services\AuditLogger;
use App\Services\InAppNotifier;
use App\Services\PaystackService;
use App\Services\WalletLedger;
use Illuminate\Support\Facades\DB;

final class ConfirmWalletFundingAction
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly InAppNotifier $notifier,
        private readonly WalletLedger $ledger,
    ) {
    }

    /**
     * Credits a top-up, but only when the gateway reports the exact amount in Naira.
     *
     * @param  array<string, mixed>  $payment  Paystack's data for the successful charge
     */
    public function confirm(WalletTransaction $transaction, array $payment, string $source = 'verify'): WalletTransaction
    {
        $this->assertMatches($transaction, $payment, $source);

        $gatewayReference = isset($payment['reference']) ? (string) $payment['reference'] : null;

        return DB::transaction(function () use ($transaction, $gatewayReference, $source): WalletTransaction {
            // Wallet first, then entry: every money path locks in this order
            $wallet = $this->ledger->lockWallet((string) $transaction->member_id);
            $transaction = WalletTransaction::query()->lockForUpdate()->findOrFail($transaction->getKey());

            if ($transaction->type !== WalletTransactionType::TOPUP
                || $transaction->status === WalletTransactionStatus::COMPLETED) {
                return $transaction;
            }

            $this->ledger->creditExisting($wallet, $transaction);

            $transaction->forceFill([
                'status' => WalletTransactionStatus::COMPLETED,
                'gateway_reference' => $gatewayReference ?? $transaction->gateway_reference,
                'completed_at' => now(),
            ])->save();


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

            if ($transaction->type !== WalletTransactionType::TOPUP
                || $transaction->status !== WalletTransactionStatus::PENDING) {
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

    /**
     * @param  array<string, mixed>  $payment
     */
    private function assertMatches(WalletTransaction $transaction, array $payment, string $source): void
    {
        $paid = $payment['amount'] ?? null;

        if ($transaction->type === WalletTransactionType::TOPUP
            && is_numeric($paid)
            && (int) $paid === PaystackService::toSubunit((string) $transaction->amount)
            && ($payment['currency'] ?? null) === 'NGN') {
            return;
        }

        $this->auditLogger->log($transaction->member, 'wallet.topup.mismatch', $transaction, [
            'reference' => $transaction->reference,
            'expected_amount' => $transaction->amount,
            'paid_subunit' => is_numeric($paid) ? (int) $paid : null,
            'currency' => $payment['currency'] ?? null,
            'source' => $source,
        ]);

        throw new WalletFundingMismatchException();
    }
}
