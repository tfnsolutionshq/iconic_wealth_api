<?php

declare(strict_types=1);

namespace App\Exceptions;

class InvalidWalletTransactionStatusException extends DomainException
{
    public function __construct(string $status)
    {
        parent::__construct(
            "This withdrawal cannot be actioned because it is already {$status}.",
            422,
            'invalid_wallet_transaction_status',
        );
    }
}
