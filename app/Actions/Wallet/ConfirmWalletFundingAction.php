<?php

declare(strict_types=1);

namespace App\Actions\Wallet;

use App\Enums\WalletTransactionStatus;
use App\Models\WalletTransaction;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

final class ConfirmWalletFundingAction
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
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

            return $transaction;
        });
    }
}
