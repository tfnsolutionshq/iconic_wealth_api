<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\BankTransferPayment;
use RuntimeException;

/**
 * Issues the short code a member writes in the narration of a bank transfer.
 *
 * Five letters and digits, case-sensitive ("aB3dE" and "AB3DE" are different
 * codes). A code is unique across the whole platform and, because transfer
 * records are never deleted, is never issued twice, even after a transfer is
 * cancelled or rejected. The unique index on the column is the final guard.
 */
final class NarrationCodeGenerator
{
    public const LENGTH = 5;

    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';

    public function generate(): string
    {
        for ($attempt = 0; $attempt < 50; $attempt++) {
            $code = '';

            for ($position = 0; $position < self::LENGTH; $position++) {
                $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }

            if (! $this->exists($code)) {
                return $code;
            }
        }

        throw new RuntimeException('Unable to generate a unique narration code.');
    }

    /**
     * The column is created with a binary collation on MySQL, so this match is
     * case-sensitive there as well as on SQLite and PostgreSQL.
     */
    public function exists(string $code): bool
    {
        return BankTransferPayment::query()->where('narration_code', $code)->exists();
    }
}
