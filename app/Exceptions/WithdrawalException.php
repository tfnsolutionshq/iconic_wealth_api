<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Support\Carbon;

class WithdrawalException extends DomainException
{
    public static function invalidStatus(string $status): self
    {
        return new self("This withdrawal cannot be actioned because it is {$status}.", 422, 'invalid_withdrawal_status');
    }

    public static function alreadyOpen(): self
    {
        return new self('You already have a withdrawal in progress.', 409, 'withdrawal_already_open');
    }

    public static function idempotencyConflict(): self
    {
        return new self('This idempotency key was already used for a different amount.', 409, 'idempotency_key_reused');
    }

    public static function noBankAccount(): self
    {
        return new self('Add your bank account before requesting a withdrawal.', 422, 'payout_account_required');
    }

    public static function securityHold(Carbon $until): self
    {
        return new self(
            'Withdrawals are paused after a recent change to the account security or bank details, until '.$until->format('j M Y, H:i').'.',
            422,
            'security_hold',
        );
    }

    public static function releaserSecurityHold(): self
    {
        return new self('Your password was changed recently, so you cannot release payments yet.', 403, 'releaser_security_hold');
    }

    public static function memberNotActive(): self
    {
        return new self('The member account is not active.', 422, 'member_not_active');
    }

    public static function sameApprover(): self
    {
        return new self('A different person must perform this step.', 403, 'separation_of_duties');
    }

    public static function superAdminOnly(): self
    {
        return new self('Only a super administrator can release payments.', 403, 'super_admin_required');
    }

    public static function destinationChanged(): self
    {
        return new self(
            'The bank details of this member no longer match the request. Reject it so the member can submit again.',
            422,
            'destination_changed',
        );
    }

    public static function ledgerMismatch(): self
    {
        return new self('The held funds do not match this request. Do not pay it; investigate first.', 422, 'ledger_mismatch');
    }

    public static function wrongPassword(): self
    {
        return new self('The password is incorrect.', 422, 'wrong_password');
    }

    public static function codeCooldown(int $seconds): self
    {
        return new self("Wait {$seconds} seconds before requesting another code.", 429, 'code_cooldown');
    }

    public static function codeDeliveryFailed(): self
    {
        return new self('The verification code could not be sent. Please try again.', 502, 'code_delivery_failed');
    }

    public static function invalidCode(): self
    {
        return new self('The verification code is invalid. Request a new one if needed.', 422, 'invalid_release_code');
    }

    public static function expiredCode(): self
    {
        return new self('The verification code has expired. Request a new one.', 422, 'expired_release_code');
    }

    public static function tooManyAttempts(): self
    {
        return new self('Too many wrong codes. Request a new one.', 429, 'too_many_code_attempts');
    }

    public static function insufficientGatewayBalance(): self
    {
        return new self('The Paystack balance is too low for this transfer.', 422, 'insufficient_gateway_balance');
    }

    public static function noTransfer(): self
    {
        return new self('No transfer has been sent for this withdrawal.', 422, 'no_transfer');
    }

    public static function transferExists(): self
    {
        return new self('Paystack already has a transfer for this withdrawal, so it cannot be rejected.', 409, 'transfer_exists');
    }

    public static function transferRefused(string $reason): self
    {
        return new self("The transfer was not sent: {$reason}", 422, 'transfer_refused');
    }
}
