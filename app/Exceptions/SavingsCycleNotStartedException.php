<?php

declare(strict_types=1);

namespace App\Exceptions;

class SavingsCycleNotStartedException extends DomainException
{
    public function __construct(int $year)
    {
        parent::__construct(
            "Your savings cycle does not start until January {$year}. You cannot set a target for the current cycle.",
            422,
            'savings_cycle_not_started',
        );
    }
}
