<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * State of a single savings payment.
 */
enum SavingsContributionStatus: string
{
    case PENDING = 'pending';
    case CONFIRMED = 'confirmed';
    case FAILED = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::PENDING => 'Pending',
            self::CONFIRMED => 'Confirmed',
            self::FAILED => 'Failed',
        };
    }
}
