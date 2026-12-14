<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Lifecycle of a single member savings month.
 *
 * A month is created as AWAITING_TARGET, becomes OPEN once a target is set,
 * and is closed either as LOCKED (target met) or DEFAULTED (target not met)
 * — manually by the member or automatically on the cycle's lock day of the following month.
 */
enum SavingsMonthStatus: string
{
    case AWAITING_TARGET = 'awaiting_target';
    case OPEN = 'open';
    case LOCKED = 'locked';
    case DEFAULTED = 'defaulted';
    case NOT_STARTED = 'not_started';
    case UPCOMING = 'upcoming';

    public function label(): string
    {
        return match ($this) {
            self::AWAITING_TARGET => 'Awaiting target',
            self::OPEN => 'Open',
            self::LOCKED => 'Locked',
            self::DEFAULTED => 'Defaulted',
            self::NOT_STARTED => 'Not started',
            self::UPCOMING => 'Upcoming',
        };
    }

    public function isActive(): bool
    {
        return $this === self::AWAITING_TARGET || $this === self::OPEN;
    }

    public function isTerminal(): bool
    {
        return $this === self::LOCKED || $this === self::DEFAULTED;
    }
}
