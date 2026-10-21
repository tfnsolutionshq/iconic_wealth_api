<?php

declare(strict_types=1);

namespace App\Exceptions;

class InvalidPayoutAccountChangeRequestStatusException extends DomainException
{
    public function __construct(string $status)
    {
        parent::__construct(
            "This change request has already been {$status} and cannot be processed again.",
            422,
            'invalid_change_request_status'
        );
    }
}
