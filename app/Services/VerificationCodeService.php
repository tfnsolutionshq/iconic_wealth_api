<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\VerificationPurpose;
use App\Exceptions\InvalidVerificationCodeException;
use App\Exceptions\TooManyVerificationAttemptsException;
use App\Exceptions\VerificationCodeExpiredException;
use App\Models\EmailVerificationCode;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;

final class VerificationCodeService
{
    /**
     * @return array{code: string, expires_at: Carbon}
     */
    public function issue(User $user, VerificationPurpose $purpose = VerificationPurpose::EMAIL_VERIFICATION): array
    {
        EmailVerificationCode::query()
            ->where('user_id', $user->id)
            ->where('purpose', $purpose->value)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => now()]);

        $length = (int) config('iconic.verification.code_length', 6);
        $expiresAt = now()->addMinutes((int) config('iconic.verification.expires_in_minutes', 10));

        $code = str_pad(
            (string) random_int(0, (10 ** $length) - 1),
            $length,
            '0',
            STR_PAD_LEFT
        );

        EmailVerificationCode::query()->create([
            'user_id' => $user->id,
            'purpose' => $purpose,
            'code_hash' => Hash::make($code),
            'attempts' => 0,
            'expires_at' => $expiresAt,
            'last_sent_at' => now(),
        ]);

        return [
            'code' => $code,
            'expires_at' => $expiresAt,
        ];
    }

    public function verify(User $user, string $code, VerificationPurpose $purpose = VerificationPurpose::EMAIL_VERIFICATION): EmailVerificationCode
    {
        $record = EmailVerificationCode::query()
            ->where('user_id', $user->id)
            ->where('purpose', $purpose->value)
            ->whereNull('consumed_at')
            ->latest('last_sent_at')
            ->first();

        if ($record === null) {
            throw new InvalidVerificationCodeException();
        }

        if ($record->isExpired()) {
            $record->forceFill(['consumed_at' => now()])->save();

            throw new VerificationCodeExpiredException();
        }

        $maxAttempts = (int) config('iconic.verification.max_attempts', 5);

        if ($record->attempts >= $maxAttempts) {
            $record->forceFill(['consumed_at' => now()])->save();

            throw new TooManyVerificationAttemptsException();
        }

        if (! Hash::check($code, $record->code_hash)) {
            $record->increment('attempts');
            $record->refresh();

            if ($record->attempts >= $maxAttempts) {
                $record->forceFill(['consumed_at' => now()])->save();

                throw new TooManyVerificationAttemptsException();
            }

            throw new InvalidVerificationCodeException();
        }

        $record->forceFill(['consumed_at' => now()])->save();

        return $record;
    }

    public function canResend(User $user, VerificationPurpose $purpose = VerificationPurpose::EMAIL_VERIFICATION): bool
    {
        return $this->secondsUntilResend($user, $purpose) === 0;
    }

    public function secondsUntilResend(User $user, VerificationPurpose $purpose = VerificationPurpose::EMAIL_VERIFICATION): int
    {
        $latest = EmailVerificationCode::query()
            ->where('user_id', $user->id)
            ->where('purpose', $purpose->value)
            ->latest('last_sent_at')
            ->first();

        if ($latest === null) {
            return 0;
        }

        $cooldown = (int) config('iconic.verification.resend_cooldown_seconds', 60);
        $availableAt = $latest->last_sent_at->copy()->addSeconds($cooldown);

        return max(0, (int) now()->diffInSeconds($availableAt, false));
    }
}
