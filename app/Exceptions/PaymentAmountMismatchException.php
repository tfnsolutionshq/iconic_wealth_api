<?php

declare(strict_types=1);

namespace App\Exceptions;

class PaymentAmountMismatchException extends DomainException
{
    public function __construct()
    {
        parent::__construct(
            'The amount confirmed by the payment gateway does not match the contribution.',
            422,
            'payment_amount_mismatch',
        );
    }
}
