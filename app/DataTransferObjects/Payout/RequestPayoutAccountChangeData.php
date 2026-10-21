<?php

declare(strict_types=1);

namespace App\DataTransferObjects\Payout;

final class RequestPayoutAccountChangeData
{
    public function __construct(
        public readonly string $accountNumber,
        public readonly ?string $bankCode,
        public readonly string $reason,
    ) {
    }

    /**
     * @param  array{account_number: string, bank_code?: ?string, reason: string}  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            accountNumber: trim((string) $data['account_number']),
            bankCode: isset($data['bank_code']) && trim((string) $data['bank_code']) !== ''
                ? trim((string) $data['bank_code'])
                : null,
            reason: trim((string) $data['reason']),
        );
    }
}
