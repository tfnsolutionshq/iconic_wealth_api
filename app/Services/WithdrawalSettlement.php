<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\WalletTransactionStatus;
use App\Enums\WalletTransactionType;
use App\Enums\WithdrawalStatus;
use App\Models\WalletTransaction;
use App\Models\WithdrawalRequest;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Closes a withdrawal: either the held money is gone to the bank, or it goes
 * back to the wallet exactly once. The caller holds a lock on the request.
 */
final class WithdrawalSettlement
{
    public function __construct(
        private readonly WalletLedger $ledger,
    ) {
    }

    public function markPaid(WithdrawalRequest $withdrawal): void
    {
        $this->assertInTransaction();

        $withdrawal->walletTransaction()->firstOrFail()->forceFill([
            'status' => WalletTransactionStatus::COMPLETED,
            'completed_at' => now(),
        ])->save();

        $withdrawal->forceFill([
            'status' => WithdrawalStatus::PAID,
            'open_member_id' => null,
            'paid_at' => now(),
            'failure_reason' => null,
        ])->save();
    }

    /**
     * @param  array<string, mixed>  $attributes  further columns to set on the request
     */
    public function refund(WithdrawalRequest $withdrawal, WithdrawalStatus $final, array $attributes = []): void
    {
        $this->assertInTransaction();

        if (! $final->isRefunded() || $withdrawal->status->isRefunded()) {
            throw new LogicException('A withdrawal can only be refunded once.');
        }

        $wallet = $this->ledger->lockWallet((string) $withdrawal->member_id);

        // The unique reference makes a second refund impossible even if the checks above were bypassed
        $reference = 'IWH-REV-'.strtoupper(str_replace('-', '', (string) $withdrawal->getKey()));

        // The fee goes back too: Paystack refunds its own charge on a transfer that did not complete
        $this->ledger->record($wallet, WalletTransactionType::REVERSAL, $withdrawal->total(), WalletTransactionStatus::COMPLETED, [
            'reference' => $reference,
            'channel' => 'withdrawal',
            'note' => 'Refund of withdrawal '.$withdrawal->walletTransaction()->value('reference'),
            'completed_at' => now(),
        ]);

        // A paid entry that Paystack later reverses stays completed; the refund entry offsets it
        WalletTransaction::query()
            ->whereKey($withdrawal->wallet_transaction_id)
            ->where('status', WalletTransactionStatus::PENDING->value)
            ->update(['status' => WalletTransactionStatus::FAILED->value, 'updated_at' => now()]);

        $withdrawal->forceFill($attributes + [
            'status' => $final,
            'open_member_id' => null,
            'release_code_hash' => null,
        ])->save();
    }

    /**
     * Used only when it is certain that no money left. The funds stay held and
     * the request needs releasing again, with a new code.
     */
    public function returnForRelease(WithdrawalRequest $withdrawal, string $reason): void
    {
        $this->assertInTransaction();

        $withdrawal->forceFill([
            'status' => WithdrawalStatus::APPROVED,
            'released_by_id' => null,
            'released_at' => null,
            'failure_reason' => $reason,
        ])->save();
    }

    private function assertInTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('A withdrawal may only be settled inside a database transaction.');
        }
    }
}
