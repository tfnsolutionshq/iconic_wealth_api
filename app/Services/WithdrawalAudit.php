<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Models\WithdrawalRequest;

/**
 * Audit entries for withdrawals. Account numbers are never written in full.
 */
final class WithdrawalAudit
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    public function log(?User $actor, string $event, WithdrawalRequest $withdrawal, array $extra = []): void
    {
        $this->auditLogger->log($actor, "wallet.withdrawal.{$event}", $withdrawal, $extra + [
            'reference' => (string) $withdrawal->walletTransaction()->value('reference'),
            'amount' => (string) $withdrawal->amount,
            'member_id' => $withdrawal->member_id,
            'destination' => "{$withdrawal->bank_name} {$withdrawal->maskedAccountNumber()}",
        ]);
    }
}
