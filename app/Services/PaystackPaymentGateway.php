<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\Payments\PaymentGateway;
use App\DataTransferObjects\Savings\PaymentChargeResult;
use App\Models\User;

/**
 * Online savings gateway backed by Paystack.
 *
 * A charge is never settled immediately: the member is redirected to the
 * Paystack hosted checkout and the contribution is confirmed later through the
 * webhook or the verify endpoint.
 */
final class PaystackPaymentGateway implements PaymentGateway
{
    public function __construct(
        private readonly PaystackService $paystack,
    ) {
    }

    public function name(): string
    {
        return 'paystack';
    }

    public function charge(User $member, string $reference, string $amount): PaymentChargeResult
    {
        $transaction = $this->paystack->initialize((string) $member->email, $reference, $amount);

        return new PaymentChargeResult(
            settled: false,
            gatewayReference: isset($transaction['reference'])
                ? (string) $transaction['reference']
                : $reference,
            redirectUrl: isset($transaction['authorization_url'])
                ? (string) $transaction['authorization_url']
                : null,
            accessCode: isset($transaction['access_code'])
                ? (string) $transaction['access_code']
                : null,
        );
    }
}
