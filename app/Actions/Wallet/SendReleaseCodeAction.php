<?php

declare(strict_types=1);

namespace App\Actions\Wallet;

use App\Enums\WithdrawalStatus;
use App\Exceptions\WithdrawalException;
use App\Mail\SystemNotificationMail;
use App\Models\User;
use App\Models\WithdrawalRequest;
use App\Services\WithdrawalAudit;
use App\Services\WithdrawalGuard;
use App\Services\WithdrawalNotifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Emails a one-time code that releases one withdrawal and nothing else. The
 * releaser proves the password first, so a stolen session is not enough.
 */
final class SendReleaseCodeAction
{
    public function __construct(
        private readonly WithdrawalGuard $guard,
        private readonly WithdrawalAudit $audit,
        private readonly WithdrawalNotifier $notifier,
    ) {
    }

    public function execute(User $releaser, WithdrawalRequest $withdrawal, string $password): Carbon
    {
        $releaser = User::query()->findOrFail($releaser->getKey());

        if (! Hash::check($password, (string) $releaser->password)) {
            $this->audit->log($releaser, 'release_password_failed', $withdrawal);

            throw WithdrawalException::wrongPassword();
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $expiresAt = now()->addMinutes((int) config('iconic.verification.expires_in_minutes', 10));

        $withdrawal = DB::transaction(function () use ($releaser, $withdrawal, $code, $expiresAt): WithdrawalRequest {
            $withdrawal = WithdrawalRequest::query()->lockForUpdate()->findOrFail($withdrawal->getKey());

            if ($withdrawal->status !== WithdrawalStatus::APPROVED) {
                throw WithdrawalException::invalidStatus($withdrawal->status->value);
            }

            $this->guard->assertMayRelease($releaser, $withdrawal);
            $this->guard->assertPayable($releaser, $withdrawal);

            $cooldown = (int) config('iconic.verification.resend_cooldown_seconds', 60);
            $availableAt = $withdrawal->release_code_sent_at?->copy()->addSeconds($cooldown);

            if ($availableAt !== null && $availableAt->isFuture()) {
                throw WithdrawalException::codeCooldown(max(1, (int) now()->diffInSeconds($availableAt)));
            }

            $withdrawal->forceFill([
                'release_code_hash' => Hash::make($code),
                'release_code_user_id' => $releaser->getKey(),
                'release_code_sent_at' => now(),
                'release_code_expires_at' => $expiresAt,
                'release_code_attempts' => 0,
            ])->save();

            $this->audit->log($releaser, 'release_code_sent', $withdrawal);

            return $withdrawal;
        });

        try {
            // Sent immediately: a security code must not wait for a queue worker
            Mail::to($releaser->email)->send($this->mail($releaser, $withdrawal, $code));
        } catch (Throwable $exception) {
            report($exception);

            $withdrawal->forceFill(['release_code_hash' => null, 'release_code_sent_at' => null])->save();

            throw WithdrawalException::codeDeliveryFailed();
        }

        return $expiresAt;
    }

    private function mail(User $releaser, WithdrawalRequest $withdrawal, string $code): SystemNotificationMail
    {
        $formatted = $this->notifier->amount($withdrawal);
        $title = 'Payment release code';

        return new SystemNotificationMail(
            recipientName: (string) $releaser->first_name,
            subjectLine: $title.' — '.config('iconic.brand.name'),
            heading: $title,
            bodyMessage: "Enter this code to send {$formatted}. If you did not ask for it, change your password now.",
            details: [
                'Code' => $code,
                'Amount' => $formatted,
                'Member' => (string) $withdrawal->member?->full_name,
                'Bank' => $withdrawal->bank_name,
                'Account number' => $withdrawal->maskedAccountNumber(),
                'Account name' => $withdrawal->account_name,
            ],
        );
    }
}
