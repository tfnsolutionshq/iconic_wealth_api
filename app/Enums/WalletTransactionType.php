<?php

declare(strict_types=1);

namespace App\Enums;

enum WalletTransactionType: string
{
    case TOPUP = 'topup';
    case WITHDRAWAL = 'withdrawal';
    case PAYOUT = 'payout';
    case REVERSAL = 'reversal';

    public function label(): string
    {
        return match ($this) {
            self::TOPUP => 'Top-up',
            self::WITHDRAWAL => 'Withdrawal',
            self::PAYOUT => 'Savings payout',
            self::REVERSAL => 'Withdrawal refund',
        };
    }

    public function isCredit(): bool
    {
        return $this !== self::WITHDRAWAL;
    }
}
