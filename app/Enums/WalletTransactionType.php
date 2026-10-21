<?php

declare(strict_types=1);

namespace App\Enums;

enum WalletTransactionType: string
{
    case TOPUP = 'topup';
    case WITHDRAWAL = 'withdrawal';

    public function label(): string
    {
        return match ($this) {
            self::TOPUP => 'Top-up',
            self::WITHDRAWAL => 'Withdrawal',
        };
    }

    public function isCredit(): bool
    {
        return $this === self::TOPUP;
    }
}
