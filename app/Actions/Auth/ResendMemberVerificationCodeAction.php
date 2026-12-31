<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Enums\UserStatus;
use App\Exceptions\DomainException;
use App\Mail\MemberVerificationCodeMail;
use App\Models\User;
use App\Services\VerificationCodeService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

final class ResendMemberVerificationCodeAction
{
    public function __construct(
        private readonly VerificationCodeService $verificationCodes,
    ) {
    }

    /**
     * @return array{expires_at: Carbon}|null
     */
    public function execute(string $email): ?array
    {
        $user = User::query()
            ->members()
            ->where('email', $email)
            ->whereIn('status', [
                UserStatus::PENDING_EMAIL_VERIFICATION->value,
                UserStatus::PENDING_PROFILE_COMPLETION->value,
            ])
            ->first();

        if ($user === null) {
            return null;
        }

        if (! $this->verificationCodes->canResend($user)) {
            $seconds = $this->verificationCodes->secondsUntilResend($user);

            throw new DomainException(
                "Please wait {$seconds} seconds before requesting another verification code.",
                429,
                'verification_code_throttled'
            );
        }

        $issuedCode = $this->verificationCodes->issue($user);

        try {
            Mail::to($user->email)->send(new MemberVerificationCodeMail(
                firstName: $user->first_name,
                code: $issuedCode['code'],
                expiresInMinutes: (int) config('iconic.verification.expires_in_minutes', 10),
            ));
        } catch (Throwable $exception) {
            Log::error('Unable to resend member verification code email.', [
                'user_id' => $user->getKey(),
                'exception' => $exception->getMessage(),
            ]);
        }

        return ['expires_at' => $issuedCode['expires_at']];
    }
}
