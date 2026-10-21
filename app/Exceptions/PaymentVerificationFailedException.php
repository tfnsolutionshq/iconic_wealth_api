<?php

declare(strict_types=1);

namespace App\Exceptions;

class PaymentVerificationFailedException extends DomainException
{
    public function __construct(string $message = 'The payment could not be verified. Please try again.')
    {
        parent::__construct($message, 422, 'payment_verification_failed');
    }
}
