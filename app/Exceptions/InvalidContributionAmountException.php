<?php

declare(strict_types=1);

namespace App\Exceptions;

class InvalidContributionAmountException extends DomainException
{
    public function __construct(string $message)
    {
        parent::__construct(
            $message,
            422,
            'invalid_contribution_amount',
        );
    }
}
