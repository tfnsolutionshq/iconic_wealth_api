<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Mail\PasswordResetLinkMail;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Throwable;

final class SendPasswordResetLinkAction
{
    /**
     * Emails a single-use password reset link. Unknown email addresses are
     * silently ignored so the endpoint never reveals whether an account exists.
     */
    public function execute(string $email): void
    {
        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            return;
        }

        $token = Password::broker()->createToken($user);

        try {
            Mail::to($user->email)->send(new PasswordResetLinkMail(
                firstName: $user->first_name,
                resetUrl: $this->resetUrl($token, $user->email),
                expiresInMinutes: (int) config('auth.passwords.users.expire', 60),
            ));
        } catch (Throwable $exception) {
            Log::error('Unable to send password reset link email.', [
                'user_id' => $user->getKey(),
                'exception' => $exception->getMessage(),
            ]);
        }
    }

    private function resetUrl(string $token, string $email): string
    {
        $base = rtrim((string) config('iconic.frontend.url'), '/');
        $path = '/'.ltrim((string) config('iconic.frontend.password_reset_path'), '/');

        return $base.$path.'?'.http_build_query([
            'token' => $token,
            'email' => $email,
        ]);
    }
}
