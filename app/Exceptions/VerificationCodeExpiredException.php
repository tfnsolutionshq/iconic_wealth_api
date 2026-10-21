<?php

declare(strict_types=1);

namespace App\Exceptions;

class VerificationCodeExpiredException extends DomainException
{
    public function __construct()
    {
        parent::__construct(
            'The verification code has expired. Please request a new code.',
            422,
            'verification_code_expired'
        );
    }
}
