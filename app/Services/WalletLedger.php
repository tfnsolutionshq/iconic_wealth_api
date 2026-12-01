<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\WalletTransactionStatus;
use App\Enums\WalletTransactionType;
use App\Exceptions\InsufficientWalletBalanceException;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The only place a wallet balance changes. Every movement happens on a locked
 * wallet row and records the balance before and after on its ledger entry.
 */
final class WalletLedger
{
    /**
     * Creates the wallet if it is missing. Call before opening a transaction that
     * members can trigger concurrently: locking a row that does not exist yet
     * makes MySQL deadlock when several requests then try to insert it.
     */
    public function ensureWallet(string $memberId): void
    {
        Wallet::query()->firstOrCreate(['member_id' => $memberId], ['balance' => '0.00']);
    }

    /**
     * Returns the member's wallet locked until the surrounding transaction ends.
     */
    public function lockWallet(string $memberId): Wallet
    {
        $this->assertInTransaction();

        // The locking read must come first: a plain read before it would fix what the rest
        // of the transaction sees (MySQL repeatable read) at a point before the lock was held
        $locked = fn (): ?Wallet => Wallet::query()->where('member_id', $memberId)->lockForUpdate()->first();

        if (($wallet = $locked()) !== null) {
            return $wallet;
        }

        // Ignores the duplicate when another request creates the wallet at the same moment
        Wallet::query()->insertOrIgnore([
            'id' => (new Wallet())->newUniqueId(),
            'member_id' => $memberId,
            'balance' => '0.00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $locked() ?? throw new LogicException('The wallet could not be created.');
    }

    /**
     * Moves money and appends the matching ledger entry.
     *
     * @param  array<string, mixed>  $attributes  reference, channel, note, completed_at
     */
    public function record(
        Wallet $wallet,
        WalletTransactionType $type,
        string $amount,
        WalletTransactionStatus $status,
        array $attributes,
    ): WalletTransaction {
        $movement = $this->move($wallet, $type->isCredit(), $amount);

        return WalletTransaction::query()->create($attributes + $movement + [
            'wallet_id' => $wallet->getKey(),
            'member_id' => $wallet->member_id,
            'type' => $type,
            'amount' => bcadd($amount, '0', 2),
            'status' => $status,
        ]);
    }

    /**
     * Credits the wallet for a ledger entry that was recorded before the money
     * arrived (a top-up awaiting payment). The caller saves the entry.
     */
    public function creditExisting(Wallet $wallet, WalletTransaction $transaction): void
    {
        $transaction->forceFill($this->move($wallet, true, (string) $transaction->amount));
    }

    /**
     * What the balance should be according to the ledger entries.
     */
    public function expectedBalance(Wallet $wallet): string
    {
        $expected = '0.00';

        foreach ($wallet->transactions()->get() as $entry) {
            $amount = (string) $entry->amount;
            $completed = $entry->status === WalletTransactionStatus::COMPLETED;

            if ($entry->type->isCredit()) {
                $expected = $completed ? bcadd($expected, $amount, 2) : $expected;

                continue;
            }

            // A withdrawal is debited when requested; ones from before that only once completed
            if ($completed || $entry->balance_after !== null) {
                $expected = bcsub($expected, $amount, 2);
            }
        }

        return $expected;
    }

    /**
     * @return array{balance_before: string, balance_after: string}
     */
    private function move(Wallet $wallet, bool $credit, string $amount): array
    {
        $this->assertInTransaction();

        if (bccomp($amount, '0', 2) <= 0) {
            throw new LogicException('A wallet movement must be a positive amount.');
        }

        $before = bcadd((string) $wallet->balance, '0', 2);

        if (! $credit && bccomp($amount, $before, 2) > 0) {
            throw new InsufficientWalletBalanceException($before);
        }

        $after = $credit ? bcadd($before, $amount, 2) : bcsub($before, $amount, 2);

        $wallet->forceFill(['balance' => $after])->save();

        return ['balance_before' => $before, 'balance_after' => $after];
    }

    private function assertInTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Wallet balances may only change inside a database transaction.');
        }
    }
}
