<?php

declare(strict_types=1);

namespace App\Enums;

enum NotificationEvent: string
{
    case PAYMENT_DUE_REMINDER = 'payment_due_reminder';
    case PAYMENT_RECEIVED = 'payment_received';
    case PAYMENT_FAILED = 'payment_failed';
    case PAYOUT_READY = 'payout_ready';
    case NEW_REGISTRATION = 'new_registration';
    case YEAR_END_ANNOUNCEMENT = 'year_end_announcement';

    public function label(): string
    {
        return match ($this) {
            self::PAYMENT_DUE_REMINDER => 'Payment due reminder',
            self::PAYMENT_RECEIVED => 'Payment received',
            self::PAYMENT_FAILED => 'Payment failed',
            self::PAYOUT_READY => 'Payout ready',
            self::NEW_REGISTRATION => 'New registration',
            self::YEAR_END_ANNOUNCEMENT => 'Year-end announcement',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}

