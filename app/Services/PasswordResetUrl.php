<?php

declare(strict_types=1);

namespace App\Services;

/**
 * The frontend page where a password reset token is redeemed.
 */
final class PasswordResetUrl
{
    public function for(string $token, string $email): string
    {
        $base = rtrim((string) config('iconic.frontend.url'), '/');
        $path = '/'.ltrim((string) config('iconic.frontend.password_reset_path'), '/');

        return $base.$path.'?'.http_build_query([
            'token' => $token,
            'email' => $email,
        ]);
    }
}
