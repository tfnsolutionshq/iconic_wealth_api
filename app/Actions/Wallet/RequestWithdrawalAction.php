<?php

declare(strict_types=1);

namespace App\Actions\Wallet;

use App\Enums\WalletTransactionStatus;
use App\Enums\WalletTransactionType;
use App\Enums\WithdrawalStatus;
use App\Exceptions\WithdrawalException;
use App\Models\User;
use App\Models\WithdrawalRequest;
use App\Services\InAppNotifier;
use App\Services\WalletLedger;
use App\Services\WalletReferenceGenerator;
use App\Services\WithdrawalFeeCalculator;
use App\Services\WithdrawalAudit;
use App\Services\WithdrawalGuard;
use App\Services\WithdrawalNotifier;
use Illuminate\Support\Facades\DB;

/**
 * Takes the money out of the spendable balance as soon as it is requested, so
 * the same funds can never be requested twice.
 */
final class RequestWithdrawalAction
{
    public function __construct(
        private readonly WalletLedger $ledger,
        private readonly WalletReferenceGenerator $references,
        private readonly WithdrawalFeeCalculator $fees,
        private readonly WithdrawalGuard $guard,
        private readonly WithdrawalAudit $audit,
        private readonly WithdrawalNotifier $notifier,
    ) {
    }

    public function execute(User $member, string $amount, ?string $note = null, ?string $idempotencyKey = null): WithdrawalRequest
    {
        $quote = $this->fees->quote($amount);
        $amount = $quote['amount'];

        $this->ledger->ensureWallet((string) $member->getKey());

        $withdrawal = DB::transaction(function () use ($member, $quote, $amount, $note, $idempotencyKey): WithdrawalRequest {
            // Concurrent requests from one member queue up on this lock
            $wallet = $this->ledger->lockWallet((string) $member->getKey());

            if ($idempotencyKey !== null) {
                $existing = WithdrawalRequest::query()
                    ->where('member_id', $member->getKey())
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing !== null) {
                    if (bccomp((string) $existing->amount, $amount, 2) !== 0) {
                        throw WithdrawalException::idempotencyConflict();
                    }

                    return $existing;
                }
            }

            if (WithdrawalRequest::query()->where('open_member_id', $member->getKey())->exists()) {
                throw WithdrawalException::alreadyOpen();
            }

            $account = $this->guard->payableAccount(User::query()->findOrFail($member->getKey()));

            // The wallet is debited the amount plus the fee; the ledger refuses when that exceeds the balance
            $entry = $this->ledger->record($wallet, WalletTransactionType::WITHDRAWAL, $quote['total'], WalletTransactionStatus::PENDING, [
                'reference' => $this->references->generate(),
                'channel' => 'bank_transfer',
                'note' => $note,
            ]);

            $withdrawal = WithdrawalRequest::query()->create([
                'member_id' => $member->getKey(),
                'wallet_transaction_id' => $entry->getKey(),
                'amount' => $amount,
                'fee' => $quote['fee'],
                'status' => WithdrawalStatus::REQUESTED,
                'note' => $note,
                'open_member_id' => $member->getKey(),
                'idempotency_key' => $idempotencyKey,
                'bank_code' => $account->bank_code,
                'bank_name' => $account->bank_name,
                'account_number' => $account->account_number,
                'account_name' => $account->account_name,
            ]);

            $this->audit->log($member, 'requested', $withdrawal);

            return $withdrawal;
        }, attempts: 3); // retried if the database picks this request as a deadlock victim

        if ($withdrawal->wasRecentlyCreated) {
            $formatted = $this->notifier->amount($withdrawal);
            $fee = InAppNotifier::formatNaira((string) $withdrawal->fee);
            $total = InAppNotifier::formatNaira($withdrawal->total());
            $this->notifier->member(
                $withdrawal,
                'withdrawal_requested',
                'Withdrawal requested',
                "Your withdrawal request for {$formatted} to {$withdrawal->bank_name} {$withdrawal->maskedAccountNumber()} has been submitted. A transfer fee of {$fee} applies, so {$total} was taken from your wallet. If you did not make it, contact support immediately.",
            );
            $this->notifier->reviewers(
                $withdrawal,
                'withdrawal_awaiting_review',
                'Withdrawal awaiting review',
                "A withdrawal of {$formatted} is awaiting review.",
            );
        }

        return $withdrawal;
    }
}
