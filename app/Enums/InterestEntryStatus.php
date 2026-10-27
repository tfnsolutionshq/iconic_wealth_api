<?php

declare(strict_types=1);

namespace App\Enums;

enum InterestEntryStatus: string
{
    case ELIGIBLE  = 'eligible';
    case FORFEITED = 'forfeited';
    case EXCEPTION = 'exception'; // forfeited but super-admin granted exception

    public function label(): string
    {
        return match ($this) {
            self::ELIGIBLE  => 'Eligible',
            self::FORFEITED => 'Forfeited',
            self::EXCEPTION => 'Exception',
        };
    }
}
