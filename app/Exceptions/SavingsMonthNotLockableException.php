<?php

declare(strict_types=1);

namespace App\Exceptions;

class SavingsMonthNotLockableException extends DomainException
{
    public function __construct()
    {
        parent::__construct(
            'This savings month has already been closed.',
            422,
            'savings_month_not_lockable',
        );
    }
}
