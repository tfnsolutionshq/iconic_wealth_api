<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Enums\SavingsRule;

class PendingChangeRequestExistsException extends DomainException
{
    public function __construct(SavingsRule $rule)
    {
        parent::__construct(
            "A pending change request already exists for the \"{$rule->label()}\" rule. "
            .'Wait for it to be reviewed before submitting another.',
            409,
            'pending_change_request_exists',
        );
    }
}
