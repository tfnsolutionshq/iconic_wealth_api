<?php

declare(strict_types=1);

namespace App\Exceptions;

class RegistrationStepException extends DomainException
{
    public function __construct(string $message = 'This registration step cannot be completed in the current state.')
    {
        parent::__construct($message, 409, 'invalid_registration_step');
    }
}
