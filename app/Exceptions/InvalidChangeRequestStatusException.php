<?php

declare(strict_types=1);

namespace App\Exceptions;

class InvalidChangeRequestStatusException extends DomainException
{
    public function __construct(string $message = 'Only pending change requests can be reviewed.')
    {
        parent::__construct($message, 409, 'change_request_not_pending');
    }
}
