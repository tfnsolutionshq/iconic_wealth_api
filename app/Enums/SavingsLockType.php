<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * How a savings month was closed.
 */
enum SavingsLockType: string
{
    case MANUAL = 'manual';
    case AUTO = 'auto';

    public function label(): string
    {
        return match ($this) {
            self::MANUAL => 'Locked by member',
            self::AUTO => 'Closed automatically',
        };
    }
}
