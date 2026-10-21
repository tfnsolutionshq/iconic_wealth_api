<?php

declare(strict_types=1);

namespace App\Exceptions;

class IdenticalPayoutAccountException extends DomainException
{
    public function __construct()
    {
        parent::__construct(
            'The new bank account details are identical to your current payout bank account.',
            422,
            'identical_payout_account'
        );
    }
}
