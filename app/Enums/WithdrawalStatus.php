<?php

declare(strict_types=1);

namespace App\Enums;

enum WithdrawalStatus: string
{
    case REQUESTED = 'requested';
    case APPROVED = 'approved';
    case PROCESSING = 'processing';
    case PAID = 'paid';
    case REJECTED = 'rejected';
    case CANCELLED = 'cancelled';
    case FAILED = 'failed';
    case REVERSED = 'reversed';

    public function label(): string
    {
        return match ($this) {
            self::REQUESTED => 'Awaiting review',
            self::APPROVED => 'Awaiting release',
            self::PROCESSING => 'Processing',
            self::PAID => 'Paid',
            self::REJECTED => 'Rejected',
            self::CANCELLED => 'Cancelled',
            self::FAILED => 'Failed',
            self::REVERSED => 'Reversed',
        };
    }

    /** The held money has been returned to the wallet. */
    public function isRefunded(): bool
    {
        return in_array($this, [self::REJECTED, self::CANCELLED, self::FAILED, self::REVERSED], true);
    }

    /**
     * The money is held and has not reached a final outcome.
     *
     * @return list<self>
     */
    public static function open(): array
    {
        return [self::REQUESTED, self::APPROVED, self::PROCESSING];
    }
}
