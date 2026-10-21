<?php

declare(strict_types=1);

namespace App\Exceptions;

class PayoutAccountAlreadyExistsException extends DomainException
{
    public function __construct()
    {
        parent::__construct(
            'You have already set up a payout bank account. To change your details, please submit an account change request.',
            422,
            'payout_account_already_exists'
        );
    }
}
