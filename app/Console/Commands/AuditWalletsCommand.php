<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\InterestPayout;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\WalletLedger;
use Illuminate\Console\Command;

/**
 * Read-only. Looks for money that does not add up and for signs that earlier
 * weaknesses in top-up and withdrawal handling were used.
 */
class AuditWalletsCommand extends Command
{
    protected $signature = 'wallet:audit';

    protected $description = 'Report wallet balances that disagree with the ledger and suspicious past actions';

    public function handle(WalletLedger $ledger): int
    {
        $findings = [];

        Wallet::query()->with('member')->lazyById(200)->each(function (Wallet $wallet) use ($ledger, &$findings): void {
            $expected = $ledger->expectedBalance($wallet);

            if (bccomp($expected, (string) $wallet->balance, 2) !== 0) {
                $findings[] = ['Balance mismatch', (string) $wallet->member?->member_id, "balance {$wallet->balance}, ledger {$expected}"];
            }
        });

        // A top-up action on anything else, or a withdrawal action on a top-up
        AuditLog::query()
            ->where('auditable_type', (new WalletTransaction())->getMorphClass())
            ->where(fn ($q) => $q->where('action', 'like', 'wallet.topup.%')->orWhere('action', 'like', 'wallet.withdrawal.%'))
            ->lazyById(500)
            ->each(function (AuditLog $log) use (&$findings): void {
                $entry = WalletTransaction::query()->find($log->auditable_id);

                if ($entry === null) {
                    return;
                }

                $expected = str_starts_with($log->action, 'wallet.topup.') ? 'topup' : 'withdrawal';

                if ($entry->type->value !== $expected) {
                    $findings[] = ['Wrong-type action', $entry->reference, "{$log->action} on a {$entry->type->value} ({$entry->amount})"];
                }
            });

        InterestPayout::query()
            ->selectRaw('interest_config_id, member_id, COUNT(*) as copies')
            ->groupBy('interest_config_id', 'member_id')
            ->havingRaw('COUNT(*) > 1')
            ->get()
            ->each(function (InterestPayout $row) use (&$findings): void {
                $findings[] = ['Duplicate payout', (string) $row->member_id, "{$row->getAttribute('copies')} payouts in one batch"];
            });

        if ($findings === []) {
            $this->info('No problems found.');

            return self::SUCCESS;
        }

        $this->table(['Finding', 'Member / reference', 'Detail'], $findings);
        $this->warn(count($findings).' finding(s). Nothing was changed.');

        return self::FAILURE;
    }
}
