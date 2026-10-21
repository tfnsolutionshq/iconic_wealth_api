<?php

declare(strict_types=1);

namespace App\Enums;

enum UserStatus: string
{
    case PENDING_EMAIL_VERIFICATION = 'pending_email_verification';
    case PENDING_PROFILE_COMPLETION = 'pending_profile_completion';
    case PENDING_APPROVAL = 'pending_approval';
    case ACTIVE = 'active';
    case REJECTED = 'rejected';
    case SUSPENDED = 'suspended';

    public function isActive(): bool
    {
        return $this === self::ACTIVE;
    }

    public function label(): string
    {
        return match ($this) {
            self::PENDING_EMAIL_VERIFICATION => 'Pending email verification',
            self::PENDING_PROFILE_COMPLETION => 'Pending profile completion',
            self::PENDING_APPROVAL => 'Pending approval',
            self::ACTIVE => 'Active',
            self::REJECTED => 'Rejected',
            self::SUSPENDED => 'Suspended',
        };
    }
}
