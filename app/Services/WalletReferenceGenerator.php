<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\WalletTransaction;
use RuntimeException;

final class WalletReferenceGenerator
{
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function generate(): string
    {
        for ($attempt = 0; $attempt < 25; $attempt++) {
            $suffix = '';

            for ($position = 0; $position < 4; $position++) {
                $suffix .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }

            $reference = 'IWH-WAL-'.now()->format('Ymd').'-'.$suffix;

            if (! WalletTransaction::query()->where('reference', $reference)->exists()) {
                return $reference;
            }
        }

        throw new RuntimeException('Unable to generate a unique wallet reference.');
    }
}
