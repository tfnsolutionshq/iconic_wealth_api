<?php

declare(strict_types=1);

namespace App\Exceptions;

class TooManyVerificationAttemptsException extends DomainException
{
    public function __construct()
    {
        parent::__construct(
            'Too many invalid verification attempts. Please request a new code.',
            429,
            'too_many_verification_attempts'
        );
    }
}
