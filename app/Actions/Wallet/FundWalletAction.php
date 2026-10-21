<?php

declare(strict_types=1);

namespace App\Actions\Wallet;

use App\Enums\WalletTransactionStatus;
use App\Enums\WalletTransactionType;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\AuditLogger;
use App\Services\PaystackService;
use App\Services\WalletReferenceGenerator;
use Illuminate\Support\Facades\DB;

final class FundWalletAction
{
    public function __construct(
        private readonly PaystackService $paystack,
        private readonly WalletReferenceGenerator $references,
        private readonly AuditLogger $auditLogger,
    ) {
    }

    /**
     * @return array{transaction: WalletTransaction, authorization_url: string, access_code: string}
     */
    public function execute(User $member, string $amount): array
    {
        $reference = $this->references->generate();

        $payment = $this->paystack->initialize(
            (string) $member->email,
            $reference,
            $amount,
        );

        return DB::transaction(function () use ($member, $amount, $reference, $payment): array {
            $wallet = Wallet::query()->firstOrCreate(
                ['member_id' => $member->getKey()],
                ['balance' => '0.00'],
            );

            $transaction = WalletTransaction::query()->create([
                'wallet_id' => $wallet->getKey(),
                'member_id' => $member->getKey(),
                'reference' => $reference,
                'type' => WalletTransactionType::TOPUP,
                'amount' => $amount,
                'status' => WalletTransactionStatus::PENDING,
                'gateway_reference' => isset($payment['reference']) ? (string) $payment['reference'] : null,
                'channel' => 'paystack',
            ]);

            $this->auditLogger->log($member, 'wallet.topup.initiated', $transaction, [
                'reference' => $reference,
                'amount' => $amount,
            ]);

            return [
                'transaction' => $transaction,
                'authorization_url' => (string) ($payment['authorization_url'] ?? ''),
                'access_code' => (string) ($payment['access_code'] ?? ''),
            ];
        });
    }
}
