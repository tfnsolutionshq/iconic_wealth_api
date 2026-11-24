<?php

declare(strict_types=1);

namespace App\Exceptions;

class UserStatusChangeException extends DomainException
{
    public function __construct(string $message = 'You are not allowed to change the status of this account.', int $statusCode = 403)
    {
        parent::__construct($message, $statusCode, 'user_status_change_denied');
    }

    public static function invalidState(string $message): self
    {
        return new self($message, 409);
    }
}
