<?php

declare(strict_types=1);

namespace App\Exceptions;

class PaymentInitializationFailedException extends DomainException
{
    public function __construct(string $message = 'The payment could not be initialized. Please try again.')
    {
        parent::__construct($message, 422, 'payment_initialization_failed');
    }
}
