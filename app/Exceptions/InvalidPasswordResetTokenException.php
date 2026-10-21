<?php

declare(strict_types=1);

namespace App\Exceptions;

class InvalidPasswordResetTokenException extends DomainException
{
    public function __construct()
    {
        parent::__construct(
            'This password reset link is invalid or has expired. Please request a new one.',
            422,
            'invalid_password_reset_token'
        );
    }
}
