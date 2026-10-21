<?php

declare(strict_types=1);

namespace App\DataTransferObjects\Savings;

/**
 * The outcome of handing a savings payment to a gateway.
 */
readonly class PaymentChargeResult
{
    public function __construct(
        public bool $settled,
        public ?string $gatewayReference = null,
        public ?string $redirectUrl = null,
        public ?string $accessCode = null,
    ) {
    }
}
