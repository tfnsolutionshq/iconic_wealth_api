<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Enums\UserStatus;

class AccountNotActiveException extends DomainException
{
    public static function forStatus(UserStatus $status): self
    {
        $message = match ($status) {
            UserStatus::PENDING_EMAIL_VERIFICATION => 'Please verify your email address before signing in.',
            UserStatus::PENDING_PROFILE_COMPLETION => 'Please complete your registration before signing in.',
            UserStatus::PENDING_APPROVAL => 'Your registration is awaiting administrator approval.',
            UserStatus::REJECTED => 'Your registration was not approved. Please contact support.',
            UserStatus::SUSPENDED => 'Your account has been suspended. Please contact support.',
            UserStatus::ACTIVE => 'Your account is not available.',
        };

        return new self($message, 403, 'account_not_active');
    }
}
