<?php

declare(strict_types=1);

namespace App\Exceptions;

class SavingsMonthNotFoundException extends DomainException
{
    public function __construct()
    {
        parent::__construct(
            'The requested savings month was not found.',
            404,
            'savings_month_not_found',
        );
    }
}
