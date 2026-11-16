<?php

declare(strict_types=1);

namespace App\Exceptions;

class InvalidContributionAmountException extends DomainException
{
    public function __construct(string $platformCharge, ?string $message = null)
    {
        parent::__construct(
            $message ?? "The payment amount must be greater than the platform charge of {$platformCharge}.",
            422,
            'invalid_contribution_amount',
        );
    }
}
