<?php

declare(strict_types=1);

namespace App\Services;

final class PhoneNumberNormalizer
{
    public function normalize(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if ($digits === '') {
            return '';
        }

        if (str_starts_with($digits, '234')) {
            $digits = substr($digits, 3);
        } elseif (str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }

        return '+234'.$digits;
    }

    public function isValid(string $phone): bool
    {
        return preg_match('/^\+234[789][01]\d{8}$/', $this->normalize($phone)) === 1;
    }

    public function looksLikePhone(string $value): bool
    {
        $value = trim($value);

        if ($value === '' || str_contains($value, '@')) {
            return false;
        }

        return preg_match('/^\+?[0-9\s\-().]+$/', $value) === 1;
    }
}
