<?php

declare(strict_types=1);

namespace App\Exceptions;

class InvalidVerificationCodeException extends DomainException
{
    public function __construct()
    {
        parent::__construct(
            'The verification code is invalid. Please check the code and try again.',
            422,
            'invalid_verification_code'
        );
    }
}
