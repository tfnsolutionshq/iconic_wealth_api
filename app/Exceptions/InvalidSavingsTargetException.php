<?php

declare(strict_types=1);

namespace App\Exceptions;

class InvalidSavingsTargetException extends DomainException
{
    public function __construct(string $minimum, bool $alreadySaved = false)
    {
        $message = $alreadySaved
            ? "The target cannot be less than the amount already saved ({$minimum})."
            : "The monthly target must be at least the minimum per payment of {$minimum}.";

        parent::__construct($message, 422, 'invalid_savings_target');
    }
}
