<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\DataTransferObjects\Auth\RegisterMemberData;
use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Mail\MemberVerificationCodeMail;
use App\Models\User;
use App\Services\MemberIdGenerator;
use App\Services\PhoneNumberNormalizer;
use App\Services\VerificationCodeService;
use App\Support\Roles;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Throwable;

final class RegisterMemberAction
{
    public function __construct(
        private readonly MemberIdGenerator $memberIds,
        private readonly PhoneNumberNormalizer $phones,
        private readonly VerificationCodeService $verificationCodes,
    ) {
    }

    /**
     * @return array{user: User, expires_at: Carbon}
     */
    public function execute(RegisterMemberData $data): array
    {
        $referrer = $this->resolveReferrer($data->referredBy);

        [$user, $issuedCode] = DB::transaction(function () use ($data, $referrer): array {
            $user = User::query()->create([
                'member_id' => $this->memberIds->generate(),
                'user_type' => UserType::MEMBER,
                'status' => UserStatus::PENDING_EMAIL_VERIFICATION,
                'first_name' => $data->firstName,
                'last_name' => $data->lastName,
                'dob' => $data->dob,
                'gender' => $data->gender,
                'email' => $data->email,
                'phone' => $data->phone,
                'state_of_residence' => $data->stateOfResidence,
                'residential_address' => $data->residentialAddress,
                'how_heard_about_us' => $data->howHeardAboutUs,
                'referred_by_id' => $referrer?->getKey(),
                'password' => null,
            ]);

            $user->assignRole(Roles::MEMBER);

            return [$user, $this->verificationCodes->issue($user)];
        });

        $this->sendVerificationCode($user, $issuedCode['code']);

        return [
            'user' => $user,
            'expires_at' => $issuedCode['expires_at'],
        ];
    }

    private function resolveReferrer(?string $value): ?User
    {
        if ($value === null || $value === '') {
            return null;
        }

        $referrer = User::query()
            ->members()
            ->active()
            ->where('member_id', strtoupper($value))
            ->first();

        if ($referrer === null && $this->phones->looksLikePhone($value) && $this->phones->isValid($value)) {
            $referrer = User::query()
                ->members()
                ->active()
                ->where('phone', $this->phones->normalize($value))
                ->first();
        }

        if ($referrer === null) {
            throw ValidationException::withMessages([
                'referred_by' => ['The referral member ID or phone number does not belong to an active member.'],
            ]);
        }

        return $referrer;
    }

    private function sendVerificationCode(User $user, string $code): void
    {
        try {
            Mail::to($user->email)->send(new MemberVerificationCodeMail(
                firstName: $user->first_name,
                code: $code,
                expiresInMinutes: (int) config('iconic.verification.expires_in_minutes', 10),
            ));
        } catch (Throwable $exception) {
            Log::error('Unable to send member verification code email.', [
                'user_id' => $user->getKey(),
                'exception' => $exception->getMessage(),
            ]);
        }
    }
}
