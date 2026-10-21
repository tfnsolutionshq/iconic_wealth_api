<?php

declare(strict_types=1);

namespace App\Exceptions;

class RoleAssignmentException extends DomainException
{
    public function __construct(string $message = 'You are not allowed to assign this role.')
    {
        parent::__construct($message, 403, 'role_assignment_denied');
    }
}
