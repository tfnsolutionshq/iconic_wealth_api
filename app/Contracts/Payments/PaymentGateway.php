<?php

declare(strict_types=1);

namespace App\Contracts\Payments;

use App\DataTransferObjects\Savings\PaymentChargeResult;
use App\Models\User;

/**
 * A savings payment gateway.
 *
 * The cooperative settles payments with Paystack: the gateway returns an
 * unsettled result carrying a redirect URL and the contribution is confirmed
 * later through the webhook or the verify endpoint.
 */
interface PaymentGateway
{
    /**
     * The identifier persisted on the contribution row.
     */
    public function name(): string;

    /**
     * Send a member's savings payment to the gateway.
     */
    public function charge(User $member, string $reference, string $amount): PaymentChargeResult;
}
