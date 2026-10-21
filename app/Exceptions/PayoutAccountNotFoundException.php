<?php

declare(strict_types=1);

namespace App\Exceptions;

class PayoutAccountNotFoundException extends DomainException
{
    public function __construct(string $message = 'No active payout bank account found. Please set up your payout account first.')
    {
        parent::__construct(
            $message,
            404,
            'payout_account_not_found'
        );
    }
}
