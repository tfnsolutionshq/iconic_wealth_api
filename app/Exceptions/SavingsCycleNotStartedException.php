<?php

declare(strict_types=1);

namespace App\Exceptions;

class SavingsCycleNotStartedException extends DomainException
{
    public function __construct(int $year)
    {
        parent::__construct(
            "There is no month open for you to save into. Saving starts again in January {$year}.",
            422,
            'savings_cycle_not_started',
        );
    }
}
