<?php

declare(strict_types=1);

namespace App\Exceptions;

class SavingsCycleNotAssignedException extends DomainException
{
    public function __construct()
    {
        parent::__construct(
            'You have not been assigned to a savings cycle yet. Please contact support.',
            422,
            'savings_cycle_not_assigned',
        );
    }
}
