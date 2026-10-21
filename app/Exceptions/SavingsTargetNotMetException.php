<?php

declare(strict_types=1);

namespace App\Exceptions;

class SavingsTargetNotMetException extends DomainException
{
    public function __construct(string $target, string $saved)
    {
        parent::__construct(
            "The target of {$target} has not been reached yet. Saved so far: {$saved}.",
            422,
            'savings_target_not_met',
        );
    }
}
