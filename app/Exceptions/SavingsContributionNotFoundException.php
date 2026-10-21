<?php

declare(strict_types=1);

namespace App\Exceptions;

class SavingsContributionNotFoundException extends DomainException
{
    public function __construct()
    {
        parent::__construct(
            'The requested savings contribution was not found.',
            404,
            'savings_contribution_not_found',
        );
    }
}
