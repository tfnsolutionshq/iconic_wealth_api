<?php

declare(strict_types=1);

namespace App\Exceptions;

class SavingsTargetRequiredException extends DomainException
{
    public function __construct()
    {
        parent::__construct(
            'Set a target for this savings month before making a payment.',
            422,
            'savings_target_required',
        );
    }
}
