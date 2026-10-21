<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use RuntimeException;

final class MemberIdGenerator
{
    public function generate(): string
    {
        $length = (int) config('iconic.member_id.length', 6);
        $alphabet = (string) config('iconic.member_id.alphabet');
        $maxAttempts = 25;

        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            $memberId = '';

            for ($position = 0; $position < $length; $position++) {
                $memberId .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }

            if (preg_match('/[A-Z]/', $memberId) !== 1) {
                continue;
            }

            if (! User::query()->where('member_id', $memberId)->exists()) {
                return $memberId;
            }
        }

        throw new RuntimeException('Unable to generate a unique member ID.');
    }
}
