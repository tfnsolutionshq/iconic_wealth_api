<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\Exceptions\MemberCredentialsException;
use App\Mail\MemberCredentialsMail;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\PasswordResetUrl;
use App\Services\TermiiService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends a member a single-use link to set their password, by email, SMS or
 * both. A reset also stops the current password working and signs the member
 * out everywhere; an invite is only for members who have never signed in.
 */
final class SendMemberCredentialsAction
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly PasswordResetUrl $resetUrl,
        private readonly TermiiService $sms,
    ) {
    }

    /**
     * @return array{sent: list<string>, failed: list<string>}
     */
    public function execute(User $actor, User $member, string $action, string $channel): array
    {
        $channels = $channel === 'email_and_sms' ? ['email', 'sms'] : [$channel];

        if (! $member->isActive()) {
            throw MemberCredentialsException::notActive();
        }

        $isInvite = $action === 'resend_invite';

        if ($isInvite && $member->last_login_at !== null) {
            throw MemberCredentialsException::alreadyActivated();
        }

        if (in_array('sms', $channels, true)) {
            if (! $this->sms->isConfigured()) {
                throw MemberCredentialsException::smsUnavailable();
            }

            if (blank($member->phone)) {
                throw MemberCredentialsException::noPhone();
            }
        }

        // If nothing is delivered everything rolls back, so nobody is locked out without a link
        return DB::transaction(function () use ($actor, $member, $isInvite, $channels): array {
            if (! $isInvite) {
                $member->forceFill(['password' => Str::password(40)])->save();
                $member->tokens()->delete();
                $member->markSecurityChange();
            }

            $url = $this->resetUrl->for(Password::broker()->createToken($member), (string) $member->email);
            $minutes = (int) config('auth.passwords.users.expire', 60);

            $result = ['sent' => [], 'failed' => []];

            foreach ($channels as $channel) {
                $delivered = $channel === 'sms'
                    ? $this->sms->send((string) $member->phone, $this->smsText($url, $minutes, $isInvite))
                    : $this->email($member, $url, $minutes, $isInvite);

                $result[$delivered ? 'sent' : 'failed'][] = $channel;
            }

            // A link already delivered must keep working, so a partial failure is kept
            if ($result['sent'] === []) {
                throw MemberCredentialsException::deliveryFailed();
            }

            $this->auditLogger->log($actor, $isInvite ? 'member.invite_resent' : 'member.password_reset_sent', $member, [
                'record' => $member->member_id ?? $member->full_name,
                'type' => 'members',
                'change' => ($isInvite ? 'Login invite' : 'Password reset link').' sent by '.implode(' and ', $result['sent']),
                'channels_sent' => $result['sent'],
                'channels_failed' => $result['failed'],
            ]);

            return $result;
        });
    }

    private function email(User $member, string $url, int $minutes, bool $isInvite): bool
    {
        try {
            Mail::to($member->email)->send(new MemberCredentialsMail(
                firstName: (string) $member->first_name,
                url: $url,
                expiresInMinutes: $minutes,
                isInvite: $isInvite,
            ));

            return true;
        } catch (Throwable $exception) {
            Log::error('Unable to send member credentials email.', [
                'user_id' => $member->getKey(),
                'exception' => $exception->getMessage(),
            ]);

            return false;
        }
    }

    private function smsText(string $url, int $minutes, bool $isInvite): string
    {
        $intro = $isInvite
            ? 'your account is ready. Set your password'
            : 'your password was reset. Set a new one';

        return config('iconic.brand.name').": {$intro} within {$minutes} minutes: {$url}";
    }
}
