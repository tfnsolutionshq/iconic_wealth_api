<?php

declare(strict_types=1);

namespace App\Exceptions;

class InsufficientWalletBalanceException extends DomainException
{
    public function __construct(string $balance)
    {
        parent::__construct(
            "Insufficient wallet balance. Available balance is {$balance}.",
            422,
            'insufficient_wallet_balance',
        );
    }
}
