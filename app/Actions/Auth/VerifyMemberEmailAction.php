<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Enums\UserStatus;
use App\Exceptions\InvalidVerificationCodeException;
use App\Models\User;
use App\Services\VerificationCodeService;
use App\Support\TokenAbility;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class VerifyMemberEmailAction
{
    public function __construct(
        private readonly VerificationCodeService $verificationCodes,
    ) {
    }

    /**
     * @return array{user: User, token: string, expires_at: Carbon}
     */
    public function execute(string $email, string $code): array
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
            throw new InvalidVerificationCodeException();
        }

        $this->verificationCodes->verify($user, $code);

        return DB::transaction(function () use ($user): array {
            $user->forceFill([
                'email_verified_at' => $user->email_verified_at ?? now(),
                'status' => UserStatus::PENDING_PROFILE_COMPLETION,
            ])->save();

            $user->tokens()->delete();

            $accessToken = $user->createToken(
                'member-registration',
                [TokenAbility::REGISTRATION_COMPLETE],
                now()->addMinutes((int) config('iconic.verification.registration_token_ttl_minutes', 60))
            );

            return [
                'user' => $user->fresh(),
                'token' => $accessToken->plainTextToken,
                'expires_at' => $accessToken->accessToken->expires_at,
            ];
        });
    }
}
