<?php

declare(strict_types=1);

namespace App\Exceptions;

class BankAccountVerificationFailedException extends DomainException
{
    public function __construct(string $message = 'Could not resolve bank account details. Please check the bank code and account number.')
    {
        parent::__construct(
            $message,
            422,
            'bank_account_verification_failed'
        );
    }
}
