<?php

declare(strict_types=1);

namespace App\Exceptions;

class SavingsMonthNotLockableException extends DomainException
{
    public function __construct(?string $message = null)
    {
        parent::__construct(
            $message ?? 'This savings month has already been closed.',
            422,
            'savings_month_not_lockable',
        );
    }
}
