<?php

declare(strict_types=1);

namespace App\Exceptions;

class WalletFundingMismatchException extends DomainException
{
    public function __construct()
    {
        parent::__construct(
            'The payment confirmed by Paystack does not match this wallet top-up.',
            422,
            'wallet_funding_mismatch',
        );
    }
}
