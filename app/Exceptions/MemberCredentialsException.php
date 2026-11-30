<?php

declare(strict_types=1);

namespace App\Exceptions;

class MemberCredentialsException extends DomainException
{
    public static function smsUnavailable(): self
    {
        return new self('SMS delivery is not set up. Send by email only.', 422, 'sms_not_configured');
    }

    public static function notActive(): self
    {
        return new self('Credentials can only be sent to active members.', 422, 'member_not_active');
    }

    public static function alreadyActivated(): self
    {
        return new self(
            'This member has already signed in. Use reset password instead.',
            422,
            'member_already_activated'
        );
    }

    public static function noPhone(): self
    {
        return new self('This member has no phone number. Send by email only.', 422, 'member_has_no_phone');
    }

    public static function deliveryFailed(): self
    {
        return new self(
            'The link could not be sent, so nothing was changed. Please try again.',
            502,
            'credentials_delivery_failed'
        );
    }
}
