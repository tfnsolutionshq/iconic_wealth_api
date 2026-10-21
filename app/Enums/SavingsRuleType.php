<?php

declare(strict_types=1);

namespace App\Enums;

enum SavingsRuleType: string
{
    case AMOUNT = 'amount';
    case MONTH = 'month';
    case DATE = 'date';

    public function label(): string
    {
        return match ($this) {
            self::AMOUNT => 'Amount',
            self::MONTH => 'Month',
            self::DATE => 'Date',
        };
    }
}
