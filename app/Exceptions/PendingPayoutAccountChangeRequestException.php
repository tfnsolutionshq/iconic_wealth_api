<?php

declare(strict_types=1);

namespace App\Exceptions;

class PendingPayoutAccountChangeRequestException extends DomainException
{
    public function __construct()
    {
        parent::__construct(
            'You already have a pending payout account change request awaiting administrator review.',
            422,
            'pending_payout_account_change_request_exists'
        );
    }
}
